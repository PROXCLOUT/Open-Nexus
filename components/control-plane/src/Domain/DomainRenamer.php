<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\DnsRecord;
use App\Entity\Domain;
use App\Entity\Job;
use App\Event\Events;
use App\Hosting\Dns\DnsZones;
use App\Hosting\Dns\ZoneRecords;
use App\Job\JobFailure;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `renameDomain`: a new hostname for an existing domain. As a job it is a small state machine that can wait for the ownership proof of
 * the new name (`Domain.pendingRename`; the old name keeps serving meanwhile) and then switches over: route and certificate of the new
 * name first, the old route only afterwards (removed, or kept as a 301 for `redirectDays`), managed DNS records move along when the zone
 * is ours. Every step is idempotent, the database changes last, so a repeated run finishes what a failed one began.
 *
 * Redirect: nexusd has no redirect operation yet. The redirect travels as metadata of `route.set` (`redirect: {to, status, until}`);
 * an edge that does not know it answers `op.invalid`/`args.invalid`, then the old route is removed instead (reported as `redirect: unsupported`).
 */
final readonly class DomainRenamer
{
    public const DEFAULT_REDIRECT_DAYS = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private DnsResolver $dns,
        private HostnamePolicy $policy,
        private DomainZones $zones,
        private ZoneRecords $records,
        private DnsZones $zoneJobs,
        private Events $events,
        private JobQueue $jobs,
    ) {
    }

    /** @throws ProblemException 409 domain.exists */
    public function assertFree(string $hostname, ?Domain $except = null): void
    {
        foreach ($this->em->getRepository(Domain::class)->findAll() as $other) {
            if ($other->getId() === $except?->getId()) {
                continue;
            }
            foreach ($other->getPreviousHostnames() as $previous) {
                $previous['hostname'] === $hostname && $previous['redirectUntil'] !== null && throw ProblemException::conflict('domain.exists');
            }
        }
    }

    /** The plan of a rename (what the API shows before the customer confirms) */
    public function plan(Domain $domain, string $hostname, int $redirectDays): Plan
    {
        $old = $domain->getHostname();
        $params = ['hostname' => $hostname, 'oldHostname' => $old];
        $steps = [];
        $this->needsProof($hostname) && $steps[] = ['plan.domain_rename_verify', $params];
        $steps[] = ['plan.domain_rename_certificate', $params];
        $steps[] = ['plan.domain_rename_route_switch', $params];
        $steps[] = $redirectDays > 0 ? ['plan.domain_rename_redirect', $params + ['days' => $redirectDays]] : ['plan.domain_rename_old_route_remove', $params];
        $zone = $domain->getDnsZoneId() === null ? null : $this->em->find(\App\Entity\DnsZone::class, $domain->getDnsZoneId());
        if ($zone !== null && $this->zones->find($hostname, $domain->customerId()) !== null && ($count = count($this->movable($domain, $zone))) > 0) {
            $steps[] = ['plan.domain_rename_dns_records', $params + ['count' => $count, 'zone' => $zone->getDomain()]];
        }
        $steps[] = ['plan.domain_rename_impact', $params];

        return new Plan('domain.rename', $steps, $redirectDays === 0);
    }

    /** Platform subdomains (below the base domain) are valid without proof */
    public function needsProof(string $hostname): bool
    {
        return !$this->policy->isReserved($hostname);
    }

    /**
     * The job. Result: `status` = `renamed` | `awaiting_verification` | `verification_failed` (+ `txtName`/`txtValue` while waiting).
     *
     * @return array<string, mixed>
     */
    public function run(Domain $domain, Job $job, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $payload = $job->getPayload();
        $hostname = (string) $payload['hostname'];
        $days = (int) ($payload['redirectDays'] ?? self::DEFAULT_REDIRECT_DAYS);
        if ($domain->getHostname() === $hostname && $domain->getPendingRename() === null) {
            return ['status' => 'renamed', 'hostname' => $hostname]; // a repeated run after the commit
        }
        $pending = $domain->getPendingRename();
        if ($pending === null || $pending['hostname'] !== $hostname) {
            $domain->startRename($hostname, $days, $this->needsProof($hostname));
            $this->em->flush();
            $pending = $domain->getPendingRename();
        }
        if ($pending['token'] !== null) {
            $domain->recordCheck($now);
            if (!$this->proven($pending)) {
                if ((new \DateTimeImmutable($pending['startedAt']))->modify('+'.DomainVerifier::MAX_AGE_DAYS.' days') <= $now) {
                    $domain->clearRename();
                    $this->em->flush();
                    $this->events->publish('domain.verification_failed', ['hostname' => $hostname], $this->ids($domain), 'domain.verification_failed:'.$domain->getId().':'.$hostname);

                    return ['status' => 'verification_failed', 'hostname' => $hostname];
                }
                $this->em->flush();

                return ['status' => 'awaiting_verification', 'hostname' => $hostname, 'txtName' => Domain::CHALLENGE_PREFIX.$hostname, 'txtValue' => $pending['token']];
            }
        }

        return $this->switch($domain, $job, $hostname, $days, $now);
    }

    /** Periodic (nexus:reconcile): renames whose proof has arrived are continued, expired ones are dropped. @return int renames looked at */
    public function resume(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $count = 0;
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            $pending = $domain->getPendingRename();
            if ($pending === null || $pending['token'] === null) {
                continue;
            }
            ++$count;
            $domain->recordCheck($now);
            if ($this->proven($pending)) {
                $this->enqueue($domain, 'system');
            } elseif ((new \DateTimeImmutable($pending['startedAt']))->modify('+'.DomainVerifier::MAX_AGE_DAYS.' days') <= $now) {
                $domain->clearRename();
                $this->events->publish('domain.verification_failed', ['hostname' => $pending['hostname']], $this->ids($domain), 'domain.verification_failed:'.$domain->getId().':'.$pending['hostname']);
            }
        }
        $this->em->flush();

        return $count;
    }

    public function enqueue(Domain $domain, \App\Entity\User|string $actor): Job
    {
        $pending = $domain->getPendingRename() ?? throw new \LogicException('no rename pending');

        return $this->jobs->enqueue('domain.rename', $actor, $domain->getHostname(), ['domainId' => $domain->getId(), 'hostname' => $pending['hostname'], 'redirectDays' => $pending['redirectDays']], $domain, ['type' => 'domain', 'id' => $domain->getId()]);
    }

    /** Periodic (nexus:reconcile): redirects past `redirectUntil` end, their route goes. @return int redirects ended */
    public function expireRedirects(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $ended = 0;
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            $previous = $domain->getPreviousHostnames();
            $changed = false;
            foreach ($previous as $i => $p) {
                if ($p['redirectUntil'] === null || new \DateTimeImmutable($p['redirectUntil']) > $now) {
                    continue;
                }
                try {
                    $this->cells->idempotent($domain, 'route.delete', ['host' => $p['hostname']], 'redirect-end:'.$domain->getId().':'.substr(hash('sha256', $p['hostname'].$p['redirectUntil']), 0, 16));
                } catch (NexusdException) {
                    continue; // node unreachable: the next run tries again
                }
                $previous[$i]['redirectUntil'] = null;
                $changed = true;
                ++$ended;
            }
            $changed && $domain->setPreviousHostnames($previous);
        }
        $this->em->flush();

        return $ended;
    }

    /** @return array<string, mixed> */
    private function switch(Domain $domain, Job $job, string $new, int $days, \DateTimeImmutable $now): array
    {
        $old = $domain->getHostname();
        $existing = $this->em->getRepository(Domain::class)->findOneBy(['hostname' => $new]);
        if ($existing !== null && $existing->getId() !== $domain->getId()) {
            $domain->clearRename();
            $this->em->flush();
            throw new JobFailure('domain.exists');
        }
        $environment = $domain->getEnvironment();
        $service = $domain->getService();
        $tls = 'pending';
        $redirect = 'none';
        $redirectUntil = null;
        if ($service !== null && $service->getCurrentDeploymentId() !== null && $service->routePort() !== null) {
            // the new name: route and certificate (route.set asks the edge for the certificate)
            $route = $this->cells->call($environment, 'route.set', ['host' => $new, 'service' => $service->getWorkload(), 'port' => $service->routePort()], $job->step('route.set:'.$new));
            $tls = ($route['tls'] ?? 'pending') === 'active' ? 'active' : 'pending';
            // only now the old one
            if ($days > 0) {
                $until = $now->modify('+'.$days.' days');
                try {
                    $this->cells->call($environment, 'route.set', ['host' => $old, 'service' => $service->getWorkload(), 'port' => $service->routePort(), 'redirect' => ['to' => 'https://'.$new, 'status' => 301, 'until' => $until->format(\DATE_ATOM)]], $job->step('route.redirect:'.$old));
                    $redirectUntil = $until;
                    $redirect = 'active';
                } catch (NexusdException $e) {
                    if (!in_array($e->errorCode, ['op.invalid', 'args.invalid'], true)) {
                        throw $e;
                    }
                    $this->cells->idempotent($environment, 'route.delete', ['host' => $old], $job->step('route.delete:'.$old));
                    $redirect = 'unsupported';
                }
            } else {
                $this->cells->idempotent($environment, 'route.delete', ['host' => $old], $job->step('route.delete:'.$old));
            }
        }
        $moved = $this->moveRecords($domain, $old, $new, $job);

        $domain->applyRename($new, !$this->needsProof($new), $redirectUntil);
        $domain->setCertificate($tls);
        $this->zones->link($domain);
        $this->em->flush();
        $this->events->publish('domain.renamed', ['oldHostname' => $old, 'hostname' => $new], $this->ids($domain));

        return ['status' => 'renamed', 'hostname' => $new, 'oldHostname' => $old, 'redirect' => $redirect, 'dnsRecordsMoved' => $moved];
    }

    /** @return int number of managed records moved to the zone of the new name */
    private function moveRecords(Domain $domain, string $old, string $new, Job $job): int
    {
        $oldZone = $domain->getDnsZoneId() === null ? null : $this->em->find(\App\Entity\DnsZone::class, $domain->getDnsZoneId());
        $newZone = $this->zones->find($new, $domain->customerId());
        if ($oldZone === null || $newZone === null) {
            return 0;
        }
        $oldKeys = $newKeys = [];
        $moved = 0;
        foreach ($this->movable($domain, $oldZone) as $record) {
            $name = substr($record->getName(), 0, strlen($record->getName()) - strlen($old)).$new;
            $oldKeys[] = [$record->getName(), $record->getType()];
            if ($this->records->find($newZone, $name, $record->getType(), $record->getValue(), $record->getPriority(), $record->getWeight(), $record->getPort()) === null && !$this->zoneJobs->conflicts($newZone, $name, $record->getType())) {
                $this->em->flush(); // `conflicts()` reads the database
                $this->records->add($newZone, $name, $record->getType(), $record->getValue(), $record->getTtl(), ['priority' => $record->getPriority(), 'weight' => $record->getWeight(), 'port' => $record->getPort(), 'comment' => null], $record->getManagedBy());
                $newKeys[] = [$name, $record->getType()];
                ++$moved;
            }
            $this->em->remove($record);
        }
        $this->em->flush();
        $newKeys === [] || $this->records->push($newZone, $newKeys, $job->step('dns.new'), $job->getId());
        $oldKeys === [] || $this->records->push($oldZone, $oldKeys, $job->step('dns.old'), $job->getId());

        return $moved;
    }

    /**
     * Managed records (mail, template; never the customer's own and never the zone's NS) at the old name or below it.
     *
     * @return list<DnsRecord>
     */
    private function movable(Domain $domain, \App\Entity\DnsZone $zone): array
    {
        $old = $domain->getHostname();

        return array_values(array_filter(
            $this->records->all($zone),
            static fn (DnsRecord $r) => !in_array($r->getManagedBy(), ['user', 'system'], true) && ($r->getName() === $old || str_ends_with($r->getName(), '.'.$old)),
        ));
    }

    /** @param array{hostname: string, token: string|null} $pending */
    private function proven(array $pending): bool
    {
        return $pending['token'] !== null && in_array($pending['token'], array_map('trim', $this->dns->txt(Domain::CHALLENGE_PREFIX.$pending['hostname'])), true);
    }

    /** @return array<string, string> */
    private function ids(Domain $domain): array
    {
        return ['customerId' => $domain->customerId(), 'subscriptionId' => $domain->getSubscription()->getId(), 'domainId' => $domain->getId()];
    }
}
