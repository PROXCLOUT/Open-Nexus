<?php

declare(strict_types=1);

namespace App\Reconcile;

use App\Domain\DomainVerifier;
use App\Entity\Backup;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Event\Events;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Node\CellScanner;
use App\Node\NodeMonitor;
use App\Security\TokenService;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The periodic housekeeping behind `nexus:reconcile`: node health, drift between desired and actual cells (reported, never
 * corrected), domain ownership proofs, service health, backup retention, expired API tokens.
 */
final readonly class Reconciler
{
    /** Failed probes in a row before `service.health_failed` */
    private const HEALTH_FAILURES = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private NodeMonitor $nodes,
        private CellScanner $scanner,
        private DomainVerifier $domains,
        private TokenService $tokens,
        private Cells $cells,
        private Events $events,
        private JobQueue $jobs,
        private Settings $settings,
    ) {
    }

    /** @return int number of drifting cells */
    public function run(): int
    {
        $this->tokens->purgeExpired();
        $this->domains->checkPending();
        $this->nodes->poll();
        $this->probeServices();
        $this->applyRetention();

        return $this->reportDrift();
    }

    /** Remembers the drifting cells; a `cell.drift` event for each newly drifting one. */
    private function reportDrift(): int
    {
        $drifting = array_column(array_filter($this->scanner->scan(), static fn (array $c) => $c['drift']), null, 'name');
        $known = $this->settings->getJson('reconcile.drift') ?? [];

        foreach (array_diff_key($drifting, array_flip($known)) as $name => $cell) {
            $this->events->publish('cell.drift', ['name' => $name, 'desired' => $cell['desired'], 'actual' => $cell['actual']], array_filter(['nodeId' => $cell['desiredNodeId'] ?? $cell['nodeId']]), 'cell.drift:'.$name.':'.date('YmdHi'));
        }
        $this->settings->setJson('reconcile.drift', array_keys($drifting));

        return count($drifting);
    }

    /** Three failed probes in a row: `service.health_failed`; healthy again: `service.health_recovered`. */
    private function probeServices(): void
    {
        foreach ($this->em->getRepository(Service::class)->findBy(['status' => 'online']) as $service) {
            if (!$service->getSubscription()->isActive()) {
                continue;
            }
            $before = $service->getHealthFailures();
            try {
                $status = $this->cells->call($service->getSubscription(), 'workload.status', ['service' => $service->getName()]);
            } catch (NexusdException) {
                continue; // the node is the node monitor's business
            }
            $health = $status['health'] ?? 'unknown';
            $service->recordHealth(['status' => $health === 'unhealthy' || ($status['state'] ?? '') === 'failed' ? 'unhealthy' : ($health === 'healthy' ? 'healthy' : 'unknown'), 'state' => $status['state'] ?? null, 'restarts' => $status['restarts'] ?? null, 'checks' => []]);

            $ids = ['customerId' => $service->customerId(), 'subscriptionId' => $service->getSubscription()->getId(), 'serviceId' => $service->getId()];
            $params = ['service' => $service->getName(), 'subscription' => $service->getSubscription()->getName()];
            if ($before < self::HEALTH_FAILURES && $service->getHealthFailures() >= self::HEALTH_FAILURES) {
                $this->events->publish('service.health_failed', $params + ['detail' => (string) ($status['state'] ?? 'unhealthy')], $ids, 'service.health_failed:'.$service->getId().':'.date('YmdHis'));
            } elseif ($before >= self::HEALTH_FAILURES && $service->getHealthFailures() === 0) {
                $this->events->publish('service.health_recovered', $params, $ids, 'service.health_recovered:'.$service->getId().':'.date('YmdHis'));
            }
        }
        $this->em->flush();
    }

    /** Backups older than the plan's retention go, except the newest one and the last one with a passed restore test. */
    private function applyRetention(): void
    {
        foreach ($this->em->getRepository(Subscription::class)->findBy(['status' => 'active']) as $subscription) {
            $limit = new \DateTimeImmutable('-'.$subscription->effectiveLimits()['backupRetentionDays'].' days');
            $ready = $this->em->getRepository(Backup::class)->findBy(['subscription' => $subscription, 'status' => 'ready'], ['createdAt' => 'DESC', 'id' => 'DESC']);
            $keep = [($ready[0] ?? null)?->getId()];
            foreach ($ready as $backup) {
                if ($backup->isRestoreProven()) {
                    $keep[] = $backup->getId(); // newest proven one
                    break;
                }
            }
            foreach ($ready as $backup) {
                if ($backup->getCreatedAt() < $limit && !in_array($backup->getId(), $keep, true)) {
                    $this->jobs->enqueue('backup.delete', JobQueue::SYSTEM, $subscription->getSlug(), ['backupId' => $backup->getId()], $subscription, ['type' => 'backup', 'id' => $backup->getId()]);
                }
            }
        }
    }
}
