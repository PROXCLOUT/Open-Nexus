<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Audit\Audit;
use App\Nexusd\Cells;
use App\Nexusd\Label;
use App\Node\NodeJoin;
use App\Node\Nodes;
use App\Security\PurgeNow;
use Doctrine\ORM\EntityManagerInterface;

/** Job types of a project: create (production cell), delete (mark), purge, move to another node, apply new limits. */
final readonly class ProjectJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private CellLifecycle $lifecycle,
        private CellMover $mover,
        private Removal $removal,
        private Events $events,
        private Nodes $nodes,
        private NodeJoin $join,
        private Audit $audit,
    ) {
    }

    public static function types(): array
    {
        return ['project.create', 'project.delete', 'project.purge', 'project.purge_now', 'project.move', 'project.apply_limits', 'node.drain', 'node.remove'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        if (str_starts_with($job->getType(), 'node.')) {
            $node = $this->em->find(Node::class, $payload['nodeId']) ?? throw new JobFailure('node.not_found');
            $job->getType() === 'node.drain' ? $this->drain($node, $job) : $this->removeNode($node, $payload['approval'] ?? null, $job);

            return null;
        }
        $project = $this->em->find(Project::class, $payload['projectId']) ?? throw new JobFailure('project.not_found');
        match ($job->getType()) {
            'project.create' => $this->create($project, $job),
            'project.delete' => $this->lifecycle->markProject($project, $job),
            'project.purge' => $this->purge($project, $payload['approvals'] ?? [], $job),
            'project.purge_now' => $this->purge($project, $payload['approvals'] ?? [], $job, (string) $payload['reason']),
            'project.move' => $this->move($project, $this->node($payload['fromNodeId']), $this->node($payload['nodeId']), $job),
            default => $this->lifecycle->applyLimits($project, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        $project = $this->em->find(Project::class, $job->getPayload()['projectId'] ?? '');
        if ($project !== null && $job->getType() === 'project.create') {
            $project->setStatus('error');
            foreach ($this->lifecycle->environments($project, ['provisioning']) as $environment) {
                $environment->setStatus('error');
            }
            $this->em->flush();
        }
    }

    /** Creates the cell of the production environment on the node of the project. */
    private function create(Project $project, Job $job): void
    {
        $project->getSubscription()->getStatus() === 'provisioning' && throw new JobFailure('subscription.not_ready', retryable: true);
        if ($project->isActive()) {
            return;
        }
        foreach ($this->lifecycle->environments($project, ['provisioning']) as $environment) {
            $this->cells->cell($environment, 'cell.create', [
                'label' => Label::of($project->getName(), $environment->getName()),
                'isolation' => $project->getIsolation()->value,
                'limits' => $environment->cellLimits(),
            ], $job->step('cell.create:'.$environment->cellId()), true);
            $environment->setStatus('active');
        }
        $project->setStatus('active');
        $this->em->flush();
        $this->events->publish('project.created', ['project' => $project->getName(), 'subscription' => $project->getSubscription()->getName()], $this->ids($project));
    }

    /** `cell.purge` per cell with the second signature, then the rows go; a deleted subscription goes with its last project. */
    public function purge(Project $project, array $approvals, Job $job, ?string $nowReason = null): void
    {
        $now = $nowReason !== null; // "Endgültig löschen": mark what is not marked yet, purge without the retention period
        $environments = $now
            ? $this->lifecycle->environments($project, ['provisioning', 'active', 'stopped', 'suspended', 'quarantined', 'error', 'pending_deletion'])
            : $this->lifecycle->environments($project, ['pending_deletion']);
        foreach ($environments as $environment) {
            $now && $this->lifecycle->markForPurge($environment, $job);
            $this->lifecycle->purgeEnvironment($environment, $approvals[$environment->cellId()] ?? null, $job, $now);
        }
        $subscription = $project->getSubscription();
        $name = $project->getName();
        $ids = $this->ids($project);
        $this->removal->project($project);
        $now && PurgeNow::audit($this->audit, $job->getActor(), 'project.purged', $ids['projectId'], $name, $nowReason, $ids['customerId'], $ids['subscriptionId'], $ids['projectId'], ['cells' => count($environments)]);
        $this->events->publish('project.purged', ['project' => $name], $ids);
        if ($subscription->getStatus() === 'deleting' && $this->em->getRepository(Project::class)->count(['subscription' => $subscription]) === 0) {
            $this->removal->subscription($subscription);
            $this->events->publish('subscription.deleted', ['subscription' => $subscription->getName()], ['customerId' => $ids['customerId'], 'subscriptionId' => $ids['subscriptionId']]);
        }
    }

    /** All cells move together; the project switches its node after the copies exist, the old cells are retired last. */
    private function move(Project $project, Node $source, Node $target, Job $job): void
    {
        $environments = $this->lifecycle->environments($project, ['active', 'suspended', 'stopped']);
        if ($project->getNode()->getId() === $source->getId()) { // not switched yet
            foreach ($environments as $i => $environment) {
                $this->mover->copy($environment, $source, $target, $job, $project->getId()."m{$i}.");
            }
            $project->moveTo($target);
            $this->em->flush();
        }
        foreach ($environments as $i => $environment) {
            $this->mover->retire($environment, $source, $job, $project->getId()."m{$i}.");
        }
        $this->events->publish('project.moved', ['project' => $project->getName(), 'node' => $target->getName()], $this->ids($project) + ['nodeId' => $target->getId()], 'project.moved:'.$job->getId().$project->getId());
    }

    private function drain(Node $node, Job $job): void
    {
        $node->setStatus('draining'); // no new placements from now on
        $this->em->flush();
        foreach ($this->em->getRepository(Project::class)->findBy(['node' => $node]) as $project) {
            if (in_array($project->getStatus(), ['active', 'suspended'], true)) {
                $this->move($project, $node, $this->nodes->place($node), $job);
            }
        }
    }

    /** Decommissioning needs the second signature (`node.decommission`, nexusd checks it); then the row goes. */
    private function removeNode(Node $node, ?array $approval, Job $job): void
    {
        $this->nodes->cellCount($node) === 0 || throw new JobFailure('node.not_empty');
        // a worker that never ran (not admitted, or already revoked) has nothing to decommission; an active one forgets its keys first, then the relay's list drops it (ADR-0029, Betrieb)
        in_array($node->getStatus(), ['joining', 'pending_approval', 'revoked'], true) || $this->nodes->decommission($node, $approval, $job);
        $node->isLocal() || $this->join->forget($node, $job->getId());
        $this->em->remove($node);
        $this->em->flush();
    }

    private function node(string $id): Node
    {
        return $this->em->find(Node::class, $id) ?? throw new JobFailure('node.not_found');
    }

    /** @return array<string, string> */
    private function ids(Project $project): array
    {
        return ['customerId' => $project->customerId(), 'subscriptionId' => $project->getSubscription()->getId(), 'projectId' => $project->getId()];
    }
}
