<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Event\Events;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Everything that changes the state of the cells of projects and subscriptions: suspend, resume, mark deleted, undelete,
 * purge, limits, egress. The jobs and controllers call it; nexusd does the work (`cell.*`).
 */
final readonly class CellLifecycle
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Events $events)
    {
    }

    /** @param string $by operator|customer|billing */
    public function suspend(Subscription $subscription, string $by, Job $job): void
    {
        if (!$subscription->isActive()) {
            return; // suspended already (retry), or not running at all
        }
        foreach ($this->projects($subscription, ['active']) as $project) {
            foreach ($this->environments($project, ['active']) as $environment) {
                foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment]) as $service) {
                    $service->setRunningBeforeSuspend($service->getStatus() === 'online');
                    $service->getStatus() === 'online' && $service->setStatus('stopped');
                }
                $this->cells->cell($environment, 'cell.stop', [], $job->step('cell.stop:'.$environment->cellId()), true);
                $environment->setStatus('suspended');
            }
            $project->suspend($by);
        }
        $subscription->suspend($by);
        $this->em->flush();
        $by === 'customer' || $this->events->publish('subscription.suspended', ['subscription' => $subscription->getName()], $this->ids($subscription));
    }

    public function resume(Subscription $subscription, Job $job): void
    {
        if (!$subscription->isSuspended()) {
            return;
        }
        foreach ($this->projects($subscription, ['suspended']) as $project) {
            foreach ($this->environments($project, ['suspended']) as $environment) {
                $this->cells->cell($environment, 'cell.start', [], $job->step('cell.start:'.$environment->cellId()), true);
                foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment]) as $service) {
                    if ($service->wasRunningBeforeSuspend()) {
                        $this->cells->call($service, 'workload.start', [], $job->step($service->getId().':start'));
                        $service->setStatus('online');
                        $service->setRunningBeforeSuspend(false);
                    }
                }
                $environment->setStatus('active');
            }
            $project->resume();
        }
        $subscription->resume();
        $this->em->flush();
        $this->events->publish('subscription.resumed', ['subscription' => $subscription->getName()], $this->ids($subscription));
    }

    /** Marks every environment of the project for deletion: cells stopped and without network, data kept for the grace period. */
    public function markProject(Project $project, Job $job): void
    {
        foreach ($this->environments($project, ['provisioning', 'active', 'stopped', 'suspended', 'error']) as $environment) {
            $this->markEnvironmentCell($environment, $job);
        }
        $purgeAfter = $this->purgeAfter($project);
        $project->markDeleted($purgeAfter);
        $this->em->flush();
        $this->events->publish('project.pending_deletion', ['project' => $project->getName(), 'purgeAfter' => $purgeAfter->format('Y-m-d\TH:i:s\Z')], $this->projectIds($project));
    }

    public function markEnvironment(Environment $environment, Job $job): void
    {
        $purgeAfter = $this->markEnvironmentCell($environment, $job);
        $this->em->flush();
        $this->events->publish(
            'environment.pending_deletion',
            ['project' => $environment->getProject()->getName(), 'environment' => $environment->getName(), 'purgeAfter' => $purgeAfter->format('Y-m-d\TH:i:s\Z')],
            $this->projectIds($environment->getProject()) + ['environmentId' => $environment->getId()],
        );
    }

    /** Takes the deletion mark off: the cells come back and start again unless the project is suspended. */
    public function undelete(Project|Environment $subject): void
    {
        $environments = $subject instanceof Project ? $this->environments($subject, ['pending_deletion']) : [$subject];
        $subject instanceof Project && $subject->undelete();
        foreach ($environments as $environment) {
            $this->cells->cell($environment, 'cell.undelete', [], null, true);
            $environment->undelete();
            if ($environment->isActive() && $environment->getProject()->isActive()) {
                $this->cells->cell($environment, 'cell.start', [], null, true);
            }
        }
        $this->em->flush();
    }

    /**
     * `cell.purge` with the second signature: nexusd checks the assertion and the grace period itself.
     *
     * @param array<string, mixed>|null $approval
     */
    public function purgeEnvironment(Environment $environment, ?array $approval, Job $job, bool $now = false): void
    {
        try {
            // `now`: "Endgültig löschen" of an operator: the same removal without waiting for purgeAfter, signed as its own operation
            $this->cells->cell($environment, $now ? 'cell.purge_now' : 'cell.purge', [], $job->step('cell.purge:'.$environment->cellId()), false, $approval);
        } catch (NexusdException $e) {
            if ($e->httpStatus !== 404) { // 404: gone already
                throw $e;
            }
        }
    }

    /** Immediate purge of an environment that is not marked yet: the cell is marked first (nexusd only purges what is `pending_deletion`), without the customer notification of a normal deletion. */
    public function markForPurge(Environment $environment, Job $job): void
    {
        $environment->isPendingDeletion() || $this->markEnvironmentCell($environment, $job);
        $this->em->flush();
    }

    /** New effective limits reach the cells (`cell.update_limits`, no restart where the backend can avoid it). */
    public function applyLimits(Project|Subscription $scope, Job $job): void
    {
        $projects = $scope instanceof Project ? [$scope] : $this->projects($scope, ['active', 'suspended']);
        foreach ($projects as $project) {
            foreach ($this->environments($project, ['active', 'suspended', 'stopped']) as $environment) {
                $this->cells->cell($environment, 'cell.update_limits', ['limits' => $environment->cellLimits()], $job->step('cell.update_limits:'.$environment->cellId()));
            }
        }
    }

    /** Puts the effective egress rule on the cell (`cell.egress.set`). */
    public function applyEgress(Environment $environment, ?string $requestId = null): void
    {
        $rule = Egress::effective($environment);
        $this->cells->cell($environment, 'cell.egress.set', ['mode' => $rule['mode'], 'allow' => $rule['allow']], $requestId);
    }

    /** @return list<Environment> of the project in one of the statuses */
    public function environments(Project $project, array $statuses): array
    {
        return $this->em->getRepository(Environment::class)->findBy(['project' => $project, 'status' => $statuses], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /** @return list<Project> */
    private function projects(Subscription $subscription, array $statuses): array
    {
        return $this->em->getRepository(Project::class)->findBy(['subscription' => $subscription, 'status' => $statuses], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    private function markEnvironmentCell(Environment $environment, Job $job): \DateTimeImmutable
    {
        $result = $this->cells->cell($environment, 'cell.delete', [], $job->step('cell.delete:'.$environment->cellId()), true);
        $purgeAfter = isset($result['purgeAfter']) ? new \DateTimeImmutable($result['purgeAfter']) : ($environment->getPurgeAfter() ?? new \DateTimeImmutable('+'.Project::GRACE_DAYS.' days'));
        $environment->markDeleted($purgeAfter);

        return $purgeAfter;
    }

    private function purgeAfter(Project $project): \DateTimeImmutable
    {
        $times = array_filter(array_map(static fn (Environment $e) => $e->getPurgeAfter(), $this->environments($project, ['pending_deletion'])));

        return $times === [] ? new \DateTimeImmutable('+'.Project::GRACE_DAYS.' days') : max($times);
    }

    /** @return array<string, string> */
    private function ids(Subscription $subscription): array
    {
        return ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()];
    }

    /** @return array<string, string> */
    private function projectIds(Project $project): array
    {
        return ['customerId' => $project->customerId(), 'subscriptionId' => $project->getSubscription()->getId(), 'projectId' => $project->getId()];
    }
}
