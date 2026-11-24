<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Entity\Isolation;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Plan\Limits;
use App\Project\CellLifecycle;
use App\Project\Projects;
use App\Project\Removal;
use Doctrine\ORM\EntityManagerInterface;

/** Lifecycle of a subscription: provision (optionally with its first project), delete (marks the projects), suspend, resume, plan and limit changes. */
final readonly class SubscriptionJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private CellLifecycle $lifecycle,
        private Projects $projects,
        private Removal $removal,
        private Events $events,
        private \App\Billing\BillingService $billing,
    ) {
    }

    public static function types(): array
    {
        return ['subscription.provision', 'subscription.delete', 'subscription.suspend', 'subscription.resume', 'subscription.change_plan', 'subscription.apply_limits'];
    }

    public function run(Job $job): ?array
    {
        $subscription = $this->em->find(Subscription::class, $job->getPayload()['subscriptionId']) ?? throw new JobFailure('subscription.not_found');

        match ($job->getType()) {
            'subscription.provision' => $this->provision($subscription, $job),
            'subscription.delete' => $this->delete($subscription, $job),
            'subscription.suspend' => $this->lifecycle->suspend($subscription, ($job->getPayload()['by'] ?? 'operator') === 'billing' ? 'billing' : 'operator', $job),
            'subscription.resume' => $this->lifecycle->resume($subscription, $job),
            default => $this->applyLimits($subscription, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        $subscription = $this->em->find(Subscription::class, $job->getPayload()['subscriptionId']);
        if ($subscription !== null && $job->getType() === 'subscription.provision') {
            $subscription->setStatus('error');
            $this->em->flush();
        }
    }

    /** A subscription has no cell: it becomes active at once; `initialProject` creates the first project (which has its own job). */
    private function provision(Subscription $subscription, Job $job): void
    {
        if ($subscription->isActive()) {
            return;
        }
        $subscription->setStatus('active');
        $this->em->flush();
        $this->events->publish('subscription.created', ['subscription' => $subscription->getName()], ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()]);
        $initial = $job->getPayload()['initialProject'] ?? null;
        if ($initial !== null && $this->em->getRepository(Project::class)->count(['subscription' => $subscription]) === 0) {
            $this->projects->create(
                $subscription,
                $initial['name'],
                $initial['slug'] ?? null,
                null,
                isset($initial['isolation']) ? Isolation::from($initial['isolation']) : null,
                $initial['limitOverrides'] ?? [],
                $job->getActor(),
            );
        }
    }

    /** Deleting is marking (N5): every project goes into its grace period; the subscription disappears with its last purged project. */
    private function delete(Subscription $subscription, Job $job): void
    {
        $this->billing->cancelAtPeriodEnd($subscription); // a billed subscription stops at the end of the paid period (best effort, never blocks)
        foreach ($this->em->getRepository(Project::class)->findBy(['subscription' => $subscription]) as $project) {
            $project->isPendingDeletion() || $this->lifecycle->markProject($project, $job);
        }
        if ($this->em->getRepository(Project::class)->count(['subscription' => $subscription]) === 0) {
            $name = $subscription->getName();
            $ids = ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()];
            $this->removal->subscription($subscription);
            $this->events->publish('subscription.deleted', ['subscription' => $name], $ids);
        }
    }

    /** Plan change or override change: new effective limits, then every cell gets them (`cell.update_limits`). */
    private function applyLimits(Subscription $subscription, Job $job): void
    {
        $payload = $job->getPayload();
        if (isset($payload['planId'])) {
            $subscription->changePlan($this->em->find(ServicePlan::class, $payload['planId']) ?? throw new JobFailure('serviceplan.not_found'));
        } else {
            $subscription->setLimitOverrides($payload['overrides']);
        }
        $this->em->flush();
        $this->lifecycle->applyLimits($subscription, $job);
    }
}
