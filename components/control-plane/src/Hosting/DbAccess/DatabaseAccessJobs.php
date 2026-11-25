<?php

declare(strict_types=1);

namespace App\Hosting\DbAccess;

use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Hosting\PortForwards;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Jobs of the external database access (ADR-0024): `database.external_access` (a customer switches it on or off for one database)
 * and `subscription.close_external_databases` (an operator took the permission away from a subscription or a plan: every open port of
 * the subscription goes). Both are audited by the job runner like every job.
 *
 * Order matters. Opening: engine first (listener + TLS), the port last. Closing: the port first, the engine afterwards - so the
 * database is never reachable from outside without its TLS setup, and a failing step leaves it closed rather than open.
 */
final readonly class DatabaseAccessJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private PortForwards $ports,
        private ExternalDatabaseAccess $access,
    ) {
    }

    public static function types(): array
    {
        return ['database.external_access', 'subscription.close_external_databases'];
    }

    public function run(Job $job): ?array
    {
        if ($job->getType() === 'subscription.close_external_databases') {
            return $this->closeSubscription($job);
        }
        $service = $this->em->find(Service::class, $job->getPayload()['serviceId'] ?? '') ?? throw new JobFailure('service.not_found');
        $service->isDatabase() || throw new JobFailure('service.kind_invalid');
        $service->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        return ($job->getPayload()['enabled'] ?? false) === true ? $this->enable($service, $job) : $this->disable($service, $job);
    }

    public function failed(Job $job): void
    {
    }

    /** @return array<string, mixed> */
    private function enable(Service $service, Job $job): array
    {
        $subscription = $service->getEnvironment()->getSubscription();
        $this->access->allowed($subscription) || throw new JobFailure('feature.disabled_for_subscription', ['feature' => 'externalDatabase']);
        $sources = $this->access->validateSources((array) ($job->getPayload()['sources'] ?? []), $this->access->anySourceAllowed($subscription));
        $previous = $service->getSpec()['externalAccess'] ?? null;
        $port = $this->access->allocatePort($service);

        $this->cells->call($service, 'database.access.set', ['external' => true], $job->step('access'));
        $this->store($service, ['enabled' => true, 'port' => $port, 'sources' => $sources, 'since' => ($previous['since'] ?? null) ?? (new \DateTimeImmutable())->format(DATE_ATOM)]);
        try {
            $this->ports->apply($this->node($service), null, $job->step('ports'));
        } catch (\Throwable $e) { // the port did not open: back to local-only, nothing stays half open
            $this->store($service, null);
            $this->cells->call($service, 'database.access.set', ['external' => false], $job->step('access:rollback'));

            throw $e;
        }

        return ['port' => $port, 'sources' => $sources];
    }

    /** @return array<string, mixed> */
    private function disable(Service $service, Job $job): array
    {
        $this->close($service, $job);

        return ['enabled' => false];
    }

    /** @return array<string, mixed> */
    private function closeSubscription(Job $job): array
    {
        $subscription = $this->em->find(Subscription::class, $job->getPayload()['subscriptionId'] ?? '') ?? throw new JobFailure('subscription.not_found');
        $any = $this->access->anySourceAllowed($subscription);
        $allowed = $this->access->allowed($subscription);
        $closed = 0;
        $incomplete = 0;
        foreach ($this->access->databases($subscription) as $service) {
            $state = $this->access->stored($service);
            // a database that stays allowed keeps its access unless it was open to "every address" and that was withdrawn
            if (!$state['enabled'] || ($allowed && ($any || !in_array('0.0.0.0/0', $state['sources'], true)))) {
                continue;
            }
            try {
                $this->close($service, $job);
            } catch (\Throwable) { // the port is closed before the engine is touched; the others must not stay open because of this one
                ++$incomplete;
            }
            ++$closed;
        }
        $incomplete === 0 || throw new JobFailure('database.external_close_incomplete', ['count' => $incomplete]);

        return ['closed' => $closed];
    }

    /** Port first, then the engine; one port list per node. */
    private function close(Service $service, Job $job): void
    {
        $this->store($service, null);
        $this->ports->apply($this->node($service), null, $job->step('ports:'.$service->getId()));
        $this->cells->call($service, 'database.access.set', ['external' => false], $job->step('access:'.$service->getId()));
    }

    /** @param array<string, mixed>|null $state null = off (port and sources are forgotten) */
    private function store(Service $service, ?array $state): void
    {
        $spec = $service->getSpec();
        if ($state === null) {
            unset($spec['externalAccess']);
        } else {
            $spec['externalAccess'] = $state;
        }
        $service->setSpec($spec);
        $this->em->flush();
    }

    private function node(Service $service): Node
    {
        return $service->getEnvironment()->getProject()->getNode();
    }
}
