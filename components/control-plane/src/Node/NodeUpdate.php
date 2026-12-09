<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\Node;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Update\UpdateRun;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Update of a worker (ADR-0029, MN-32): `system.update.apply` through the relay, always to the version the main server runs. Order: the main server
 * first (its own `system.update`), then the workers one by one. The worker restarts; `NodeMonitor` sees the new version, reads the baseline again at
 * once and the node keeps its placements only while that baseline is green.
 */
final readonly class NodeUpdate implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private NexusdClients $clients,
        private Nodes $nodes,
        private UpdateRun $run,
        private MultiNodeSwitch $switch,
    ) {
    }

    public static function types(): array
    {
        return ['node.update'];
    }

    /**
     * The version a worker is updated to, after the order checks.
     *
     * @throws ProblemException 409 node.local|node.offline|node.update_order|node.up_to_date|update.in_progress
     */
    public function target(Node $node, ?string $exceptJobId = null): string
    {
        $node->isLocal() && throw ProblemException::conflict('node.local');
        $node->isOnline() || throw ProblemException::conflict('node.offline');
        // the managed row, not the instance Nodes cached: the monitor may have recorded a newer node.info since (long-running worker, cleared manager)
        $main = $this->em->find(Node::class, $this->nodes->local()->getId())?->version();
        $run = $this->run->current();
        // the main server first: its version is known and no update of it is running
        ($main === null || ($run['state'] ?? null) === 'running') && throw ProblemException::conflict('node.update_order', ['main' => $main]);
        $node->version() === $main && throw ProblemException::conflict('node.up_to_date', ['version' => $main]);
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'node.update']) as $job) {
            !$job->isFinished() && $job->getId() !== $exceptJobId && throw ProblemException::conflict('update.in_progress', ['node' => $job->getTarget()]);
        }

        return $main;
    }

    public function run(Job $job): ?array
    {
        $this->switch->enabled() || throw new JobFailure('node.multi_disabled');
        $node = $this->em->find(Node::class, $job->getPayload()['nodeId'] ?? '') ?? throw new JobFailure('node.not_found');
        try {
            $version = $this->target($node, $job->getId());
        } catch (ProblemException $e) {
            throw new JobFailure($e->errorCode, $e->params);
        }
        $client = $this->clients->for($node);
        try {
            $result = $client->call('system.update.apply', ['version' => $version], $job->step('system.update.apply'));
        } catch (NexusdException $e) {
            if ($e->errorCode !== 'update.in_progress') {
                throw $e;
            }
            $running = $client->call('host.info')['update'] ?? null; // a run of this very version is already going: attach
            (is_array($running) && ($running['version'] ?? null) === $version) || throw new JobFailure('update.in_progress');
            $result = [];
        }

        return ['phase' => 'started', 'version' => $version, 'previous' => $result['previous'] ?? $node->version(), 'rebootRequired' => $result['rebootRequired'] ?? false];
    }

    public function failed(Job $job): void
    {
    }
}
