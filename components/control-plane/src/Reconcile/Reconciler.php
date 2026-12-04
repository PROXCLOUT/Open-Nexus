<?php

declare(strict_types=1);

namespace App\Reconcile;

use App\Capacity\Capacity;
use App\Domain\DomainRenamer;
use App\Domain\DomainVerifier;
use App\Domain\RouteReconciler;
use App\Domain\ServerDomains;
use App\Domain\TemporaryAddresses;
use App\Entity\Backup;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Event\Events;
use App\Hosting\DbAdmin\DatabaseAdminSessions;
use App\Hosting\Dns\DnsReconcileSchedule;
use App\Hosting\Ports\PortReconciler;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Node\CellScanner;
use App\Node\NodeMonitor;
use App\Security\TokenService;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The periodic housekeeping behind `nexus:reconcile`: node health, drift between desired and actual cells (reported, never
 * corrected), domain ownership proofs, service health, backup retention, expired API tokens.
 */
final class Reconciler
{
    /** Failed probes in a row before `service.health_failed` */
    private const HEALTH_FAILURES = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private NodeMonitor $nodes,
        private CellScanner $scanner,
        private DomainVerifier $domains,
        private DomainRenamer $renames,
        private ServerDomains $serverDomains,
        private TemporaryAddresses $temporary,
        private TokenService $tokens,
        private Cells $cells,
        private Events $events,
        private Settings $settings,
        private Capacity $capacity,
        private DatabaseAdminSessions $dbAdmin,
        private DnsReconcileSchedule $dnsReconcile,
        private RouteReconciler $routes,
        private PortReconciler $ports,
        private LoggerInterface $logger,
    ) {
    }

    /** @var list<string> steps of the last run that failed */
    private array $failures = [];

    /** @return int number of drifting cells */
    public function run(): int
    {
        $this->failures = [];
        $this->step('tokens', fn () => $this->tokens->purgeExpired());
        $this->step('domains', fn () => $this->domains->checkPending());
        $this->step('renames', function (): void {
            $this->renames->resume();
            $this->renames->expireRedirects();
        });
        $this->step('server-domains', function (): void {
            $this->serverDomains->reconcile();
            foreach ($this->serverDomains->all() as $serverDomain) {
                $serverDomain->isReady() && $this->temporary->backfill($serverDomain->getNode());
            }
        });
        $this->step('stack-addresses', fn () => $this->temporary->backfillStackPrograms());
        $this->step('temporary-addresses', fn () => $this->temporary->expire());
        $this->step('nodes', fn () => $this->nodes->poll());
        $this->step('routes', fn () => $this->routes->run());
        $this->step('ports', fn () => $this->ports->run());
        $this->step('services', fn () => $this->probeServices());
        $this->step('retention', fn () => $this->applyRetention());
        $this->step('capacity', fn () => $this->capacity->notify());
        $this->step('dbadmin', fn () => $this->dbAdmin->expire());
        $this->step('dns', fn () => $this->dnsReconcile->run());

        return $this->step('drift', fn () => $this->reportDrift()) ?? 0;
    }

    /** @return list<string> steps of the last run that failed (logged, the run went on) */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * One broken step (a dangling reference, a node that does not answer) must never stop the others: it is logged and
     * listed by `failures()`, the run goes on.
     */
    private function step(string $name, \Closure $step): mixed
    {
        try {
            return $step();
        } catch (\Throwable $e) {
            $this->failures[] = $name;
            $this->logger->error('Reconcile step {step} failed: {message}', ['step' => $name, 'message' => $e->getMessage(), 'exception' => $e]);

            return null;
        }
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
            try {
                $this->probeService($service);
            } catch (\Throwable $e) { // a service with a broken reference must not stop the others
                $this->failures[] = 'service:'.$service->getId();
                $this->logger->error('Reconcile: probing service {id} failed: {message}', ['id' => $service->getId(), 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
        $this->em->flush();
    }

    private function probeService(Service $service): void
    {
        if (!$service->getEnvironment()->isActive() || $service->isScriptTemplate()) {
            return;
        }
        $before = $service->getHealthFailures();
        try {
            $status = $this->cells->call($service, 'workload.status');
        } catch (NexusdException) {
            return; // the node is the node monitor's business
        }
        $health = $status['health'] ?? 'unknown';
        $service->recordHealth(['status' => $health === 'unhealthy' || ($status['state'] ?? '') === 'failed' ? 'unhealthy' : ($health === 'healthy' ? 'healthy' : 'unknown'), 'state' => $status['state'] ?? null, 'restarts' => $status['restarts'] ?? null, 'checks' => []]);

        $ids = ['customerId' => $service->customerId(), 'subscriptionId' => (string) $service->subscriptionId(), 'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(), 'serviceId' => $service->getId()];
        $params = ['service' => $service->getName(), 'subscription' => $service->getSubscription()->getName()];
        if ($before < self::HEALTH_FAILURES && $service->getHealthFailures() >= self::HEALTH_FAILURES) {
            $this->events->publish('service.health_failed', $params + ['detail' => (string) ($status['state'] ?? 'unhealthy')], $ids, 'service.health_failed:'.$service->getId().':'.date('YmdHis'));
        } elseif ($before >= self::HEALTH_FAILURES && $service->getHealthFailures() === 0) {
            $this->events->publish('service.health_recovered', $params, $ids, 'service.health_recovered:'.$service->getId().':'.date('YmdHis'));
        }
    }

    /** Backups older than the plan's retention are forgotten, except the newest one and the last one with a passed restore test. */
    private function applyRetention(): void
    {
        foreach ($this->em->getRepository(Subscription::class)->findBy(['status' => 'active']) as $subscription) {
            $limit = new \DateTimeImmutable('-'.$subscription->effectiveLimits()['backupRetentionDays'].' days');
            $ready = $this->em->createQueryBuilder()->select('b')->from(Backup::class, 'b')->join('b.environment', 'e')->join('e.project', 'p')
                ->where("p.subscription = :s AND b.status = 'ready'")->setParameter('s', $subscription)->orderBy('b.createdAt', 'DESC')->addOrderBy('b.id', 'DESC')->getQuery()->getResult();
            $perEnvironment = [];
            foreach ($ready as $backup) {
                $perEnvironment[$backup->getEnvironment()->getId()][] = $backup;
            }
            foreach ($perEnvironment as $backups) { // newest first: keep the newest and the newest proven backup of each environment
                $keep = [$backups[0]->getId()];
                foreach ($backups as $backup) {
                    if ($backup->isRestoreProven()) {
                        $keep[] = $backup->getId();
                        break;
                    }
                }
                foreach ($backups as $backup) {
                    if ($backup->getCreatedAt() < $limit && !in_array($backup->getId(), $keep, true)) {
                        $this->em->remove($backup); // the snapshot itself ages out in nexusd: `snapshot.delete` needs a human's second signature (N5)
                    }
                }
            }
        }
        $this->em->flush();
    }
}
