<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\DnsProvider;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\ServerDomain;
use App\Event\Events;
use App\Hosting\Dns\ExternalDns;
use App\Hosting\Dns\Lookup;
use App\Hosting\Ingress\IngressSettings;
use App\Hosting\Platform;
use App\Job\JobFailure;
use App\Job\JobQueue;
use App\Nexusd\NexusdException;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Server domains (ADR-0019): a domain an operator owns, connected to a node. Connecting is a job in three steps, each idempotent:
 * control (TXT proof, or API access of the DNS provider), the wildcard record `*.<domain>` -> node target, the wildcard certificate
 * `*.<domain>` (DNS-01, one certificate for all temporary addresses). Nothing here needs a new nexusd operation: the record goes through
 * the provider (API or `dns.record.set`), the certificate through `edge.route.set` (certificate only) and `edge.cert.status`.
 */
final readonly class ServerDomains
{
    public const PROOF_DAYS = 7;
    private const HOSTNAME = '/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    public function __construct(
        private EntityManagerInterface $em,
        private Platform $platform,
        private DnsResolver $dns,
        private Lookup $lookup,
        private ExternalDns $external,
        private Secrets $secrets,
        private DnsTarget $target,
        private IngressSettings $ingress,
        private HostnamePolicy $policy,
        private Events $events,
        private JobQueue $jobs,
    ) {
    }

    /** @throws ProblemException 422 validation.failed|domain.reserved, 409 serverdomain.exists|domain.exists */
    public function normalize(string $hostname): string
    {
        $hostname = mb_strtolower(rtrim(trim($hostname), '.'));
        preg_match(self::HOSTNAME, $hostname) === 1 || throw ProblemException::invalid('hostname', 'valid DNS name');
        if ($this->policy->isReserved($hostname)) {
            // the one exception: exactly one label below the base domain (`apps.<base>`), see assertOwnNamespace()
            $label = $this->policy->serverDomainLabel($hostname);
            $label === null && throw new ProblemException(422, 'domain.reserved');
            $this->assertOwnNamespace($hostname, $label);
        }
        $this->em->getRepository(ServerDomain::class)->findOneBy(['hostname' => $hostname]) !== null && throw ProblemException::conflict('serverdomain.exists');
        $this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]) !== null && throw ProblemException::conflict('domain.exists');
        foreach ($this->all() as $other) {
            ($other->covers($hostname) || str_ends_with($other->getHostname(), '.'.$hostname)) && throw ProblemException::conflict('serverdomain.exists'); // never nested
        }

        return $hostname;
    }

    /**
     * A server domain directly below the base domain takes over that whole name: platform addresses are `<service>.<project>.<base>`, so
     * no project may use the label as slug, and no hostname may exist at or below the name (namespace ownership).
     *
     * @throws ProblemException 409 serverdomain.slug_in_use|serverdomain.namespace_in_use
     */
    private function assertOwnNamespace(string $hostname, string $label): void
    {
        $this->em->getRepository(Project::class)->findOneBy(['slug' => $label]) !== null && throw ProblemException::conflict('serverdomain.slug_in_use', ['slug' => $label]);
        $used = $this->em->createQuery('SELECT COUNT(d.id) FROM '.Domain::class.' d WHERE d.hostname = :host OR d.hostname LIKE :below')
            ->setParameter('host', $hostname)->setParameter('below', '%.'.$hostname)->getSingleScalarResult();
        (int) $used > 0 && throw ProblemException::conflict('serverdomain.namespace_in_use', ['hostname' => $hostname]);
    }

    /**
     * Is the slug taken by a server domain directly below the base domain? Then a project must not use it.
     *
     * @throws ProblemException 409 project.slug_reserved
     */
    public function assertSlugAllowed(string $slug): void
    {
        $this->slugReserved($slug) && throw ProblemException::conflict('project.slug_reserved', ['slug' => $slug]);
    }

    public function slugReserved(string $slug): bool
    {
        return $this->em->getRepository(ServerDomain::class)->findOneBy(['hostname' => $this->policy->slugNamespace($slug)]) !== null;
    }

    public function provider(?string $id): ?DnsProvider
    {
        if ($id === null) {
            return null;
        }
        $provider = $this->em->find(DnsProvider::class, $id) ?? throw ProblemException::invalid('dnsProviderId', 'known DNS provider');

        return $provider->getType() === 'manual' ? null : $provider;
    }

    /** @return list<ServerDomain> */
    public function all(): array
    {
        return $this->em->getRepository(ServerDomain::class)->findBy([], ['hostname' => 'ASC']);
    }

    /** @return list<ServerDomain> */
    public function ofNode(Node $node): array
    {
        return $this->em->getRepository(ServerDomain::class)->findBy(['node' => $node], ['hostname' => 'ASC']);
    }

    /** The ready default domain of a node (the one new services get their address from), else null */
    public function defaultFor(Node $node): ?ServerDomain
    {
        $ready = array_values(array_filter($this->ofNode($node), static fn (ServerDomain $d) => $d->isReady()));
        foreach ($ready as $domain) {
            if ($domain->isDefault()) {
                return $domain;
            }
        }

        return $ready[0] ?? null;
    }

    public function addresses(ServerDomain $domain): int
    {
        return $this->em->getRepository(Domain::class)->count(['serverDomainId' => $domain->getId()]);
    }

    /** @return array{type: string, value: string} */
    public function target(): array
    {
        return $this->target->describe();
    }

    /** @return array<string, mixed> */
    public function view(ServerDomain $domain): array
    {
        return $domain->toArray($this->target(), $this->addresses($domain));
    }

    /** What connecting does (the API shows it before the operator confirms) */
    public function connectPlan(string $hostname, ?DnsProvider $provider): Plan
    {
        $target = $this->target();
        $params = ['hostname' => $hostname, 'wildcard' => '*.'.$hostname, 'type' => $target['type'], 'value' => $target['value']];

        return new Plan('serverdomain.connect', [
            [$provider === null ? 'plan.serverdomain_verify_txt' : 'plan.serverdomain_verify_provider', $params + ['provider' => $provider?->getName() ?? '']],
            [$provider === null ? 'plan.serverdomain_record_manual' : 'plan.serverdomain_record', $params],
            ['plan.serverdomain_certificate', $params],
            ['plan.serverdomain_ready', $params],
        ]);
    }

    public function disconnectPlan(ServerDomain $domain): Plan
    {
        $count = $this->addresses($domain);
        $params = ['hostname' => $domain->getHostname(), 'wildcard' => '*.'.$domain->getHostname(), 'count' => $count];
        $steps = [];
        $count > 0 && $steps[] = ['plan.serverdomain_disconnect_addresses', $params];
        $steps[] = ['plan.serverdomain_disconnect_certificate', $params];
        $steps[] = ['plan.serverdomain_disconnect_record', $params];

        return new Plan('serverdomain.disconnect', $steps, true);
    }

    /**
     * The connect job. Result `status`: `ready` | `awaiting_verification` | `configuring` (certificate still pending: the reconcile run continues).
     *
     * @return array<string, mixed>
     */
    public function connect(ServerDomain $domain, Job $job, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $domain->setLastErrorCode(null);
        if (!$this->proven($domain, $now)) {
            $started = $domain->getStartedAt() ?? $now;
            if ($started->modify('+'.self::PROOF_DAYS.' days') <= $now) {
                $domain->setStatus('error');
                $domain->setLastErrorCode('serverdomain.verification_failed');
                $this->em->flush();
                $this->unhealthy($domain, 'verification_failed');
                throw new JobFailure('serverdomain.verification_failed', ['hostname' => $domain->getHostname()]);
            }
            $domain->setStatus('verifying');
            $this->em->flush();

            return ['status' => 'awaiting_verification', 'txtName' => ServerDomain::CHALLENGE_PREFIX.$domain->getHostname(), 'txtValue' => $domain->getVerificationToken()];
        }
        $domain->proven();
        $domain->setStatus('configuring');
        $this->em->flush();

        $this->writeRecord($domain, $job, $now);
        if ($this->behindTunnel()) {
            // TLS ends at Cloudflare: the wildcard certificate at the edge is optional ("Full (strict)"); its absence
            // (e.g. no ACME/DNS-01 set up yet) must not keep the domain from being used (found on the first real host)
            try {
                $this->requestCertificate($domain, $job);
            } catch (NexusdException) {
            }
            $this->probeRecord($domain, $now);
            $this->refreshCertificate($domain, $now, false);
            if ($domain->getRecord()['status'] !== 'missing') {
                $this->becomeReady($domain);
            }
        } else {
            $this->ensureDns01($domain, $job);
            $this->requestCertificate($domain, $job);
            $this->refreshCertificate($domain, $now);
        }
        $this->em->flush();

        return ['status' => $domain->isReady() ? 'ready' : 'configuring', 'wildcard' => '*.'.$domain->getHostname()];
    }

    /** Periodic (nexus:reconcile): waiting connects continue, unfinished certificates are looked at, ready domains are checked. @return int domains looked at */
    public function reconcile(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $count = 0;
        foreach ($this->all() as $domain) {
            ++$count;
            try {
                match ($domain->getStatus()) {
                    'verifying' => $this->proven($domain, $now) && $this->jobs->enqueue('serverdomain.connect', JobQueue::SYSTEM, $domain->getHostname(), ['serverDomainId' => $domain->getId()], null, ['type' => 'server_domain', 'id' => $domain->getId()]),
                    'configuring' => $this->behindTunnel() ? $this->check($domain, $now) : $this->refreshCertificate($domain, $now),
                    'ready', 'error' => $this->check($domain, $now),
                    default => null,
                };
            } catch (NexusdException) {
                // node not reachable: the next run tries again (`node.offline` reports it)
            }
        }
        $this->em->flush();

        return $count;
    }

    /**
     * The health check: is the wildcard record there, is the certificate valid? `ready` domains become `error` (event `server_domain.unhealthy`)
     * and come back when both are fine again.
     */
    public function check(ServerDomain $domain, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        $this->probeRecord($domain, $now);
        $this->refreshCertificate($domain, $now, false);
        $domain->recordCheck($now);
        $record = $domain->getRecord()['status'];
        $certificate = $domain->getCertificate()['status'];
        $healthy = $record !== 'missing' && ($this->behindTunnel() || in_array($certificate, ['issued', 'renewing'], true));
        if ($domain->isReady() && !$healthy) {
            $domain->setStatus('error');
            $domain->setLastErrorCode($record === 'missing' ? 'serverdomain.record_missing' : 'serverdomain.certificate_failed');
            $this->unhealthy($domain, $record === 'missing' ? 'record_missing' : 'certificate');
        } elseif (in_array($domain->getStatus(), ['error', 'configuring'], true) && $healthy && $domain->getLastErrorCode() !== 'serverdomain.verification_failed') {
            $this->becomeReady($domain);
        }
        $this->em->flush();
    }

    /** The disconnect job: addresses go (routes removed), certificate and record at the end. Idempotent. */
    public function disconnect(ServerDomain $domain, Job $job, TemporaryAddresses $addresses): void
    {
        $domain->setStatus('disconnecting');
        $this->em->flush();
        foreach ($this->em->getRepository(Domain::class)->findBy(['serverDomainId' => $domain->getId()]) as $address) {
            $addresses->remove($address, $job);
        }
        try {
            $this->platform->call($domain->getNode(), 'edge.cert.delete', ['host' => '*.'.$domain->getHostname()], $job->step('cert.delete'));
        } catch (NexusdException $e) {
            if (!in_array($e->errorCode, ['route.not_found', 'cert.not_found'], true)) {
                throw $e;
            }
        }
        $this->deleteRecord($domain);
        $hostname = $domain->getHostname();
        $nodeId = $domain->getNode()->getId();
        $this->em->remove($domain);
        $this->em->flush();
        $this->events->publish('server_domain.disconnected', ['hostname' => $hostname], ['nodeId' => $nodeId]);
    }

    private function proven(ServerDomain $domain, \DateTimeImmutable $now): bool
    {
        $domain->recordCheck($now);
        if ($domain->getVerificationToken() === null) {
            return true;
        }
        if ($this->provider($domain->getDnsProviderId()) !== null) { // control = working API access of the provider
            $provider = $this->provider($domain->getDnsProviderId());
            $token = $provider->getApiToken();
            if ($token === null && !$provider->isPowerDns()) {
                throw new JobFailure('dns.provider_auth_failed');
            }
            if (!$provider->isPowerDns()) {
                foreach ($this->external->verify($provider->getType(), $this->secrets->decrypt((string) $token), $provider->getAccountId()) as $check) {
                    $check['ok'] || throw new JobFailure($check['code'] ?? 'dns.provider_auth_failed');
                }
            }

            return true;
        }

        return in_array($domain->getVerificationToken(), array_map('trim', $this->dns->txt(ServerDomain::CHALLENGE_PREFIX.$domain->getHostname())), true);
    }

    /** The wildcard record at the provider; a manual domain only shows it (the operator sets it) */
    private function writeRecord(ServerDomain $domain, Job $job, \DateTimeImmutable $now): void
    {
        $provider = $this->provider($domain->getDnsProviderId());
        if ($provider === null) {
            $this->probeRecord($domain, $now);

            return;
        }
        $target = $this->target();
        $rrset = ['name' => '*.'.$domain->getHostname(), 'type' => $target['type'], 'ttl' => 300, 'records' => [$target['value']], 'proxied' => $this->ingress->mode() === 'tunnel' && $provider->getType() === 'cloudflare'];
        $this->atProvider($domain, $provider, static fn (string $zone, ?ExternalDns $api, string $token) => $api?->setRrsets($provider->getType(), $token, $zone, [$rrset]), $job, [$rrset]);
        $domain->setRecord('ok', $now); // written; the health check reads it back later (propagation takes a moment)
    }

    private function deleteRecord(ServerDomain $domain): void
    {
        $provider = $this->provider($domain->getDnsProviderId());
        if ($provider === null) {
            return;
        }
        $target = $this->target();
        $rrset = ['name' => '*.'.$domain->getHostname(), 'type' => $target['type']];
        try {
            $this->atProvider($domain, $provider, static fn (string $zone, ?ExternalDns $api, string $token) => $api?->deleteRrsets($provider->getType(), $token, $zone, [$rrset]), null, $rrset, true);
        } catch (JobFailure) {
            // the record is gone with the zone or was never written: nothing left to remove
        }
    }

    /**
     * Runs `$call` against the zone that carries the domain: the stored/entered zone, else the hostname and its parents (a provider that does
     * not know a zone answers `dns.provider_unreachable`: the next parent is tried).
     *
     * @param \Closure(string, ?ExternalDns, string): mixed $call
     * @param array<mixed>                                  $rrsets
     */
    private function atProvider(ServerDomain $domain, DnsProvider $provider, \Closure $call, ?Job $job, array $rrsets, bool $delete = false): void
    {
        $labels = explode('.', $domain->getHostname());
        $candidates = $domain->getZone() !== null ? [$domain->getZone()] : [];
        for ($i = 0; $i < count($labels) - 1; ++$i) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }
        $last = null;
        foreach (array_unique($candidates) as $zone) {
            try {
                if ($provider->isPowerDns()) {
                    $name = $delete ? 'dns.record.delete' : 'dns.record.set';
                    $this->platform->call($this->platform->node($provider->getPrimaryNodeId()), $name, ['zone' => $zone, 'rrsets' => $delete ? [$rrsets] : $rrsets], $job?->step('record.'.$zone));
                } else {
                    $call($zone, $this->external, $this->secrets->decrypt((string) $provider->getApiToken()));
                }
                $domain->setZone($zone);

                return;
            } catch (\RuntimeException $e) {
                if ($e->getMessage() === 'dns.provider_auth_failed') {
                    throw new JobFailure('dns.provider_auth_failed');
                }
                $last = $e;
            } catch (NexusdException $e) {
                $last = $e;
            }
        }

        throw new JobFailure('serverdomain.dns_failed', ['hostname' => $domain->getHostname(), 'detail' => $last?->getMessage() ?? '']);
    }

    /** Is something answering for a name below the domain? A proxied wildcard answers with the proxy's addresses, so only "exists" is checked. */
    private function probeRecord(ServerDomain $domain, \DateTimeImmutable $now): void
    {
        $name = 'nexus-probe.'.$domain->getHostname();
        $found = [...$this->lookup->records($name, 'A'), ...$this->lookup->records($name, 'AAAA'), ...$this->lookup->records($name, 'CNAME')];
        $domain->setRecord($found !== [] ? 'ok' : ($this->provider($domain->getDnsProviderId()) === null && $domain->getRecord()['status'] === 'unknown' ? 'unknown' : 'missing'), $now);
    }

    /** Behind a Cloudflare Tunnel the certificate visitors see comes from Cloudflare. */
    private function behindTunnel(): bool
    {
        return ($this->ingress->all()['mode'] ?? null) === 'tunnel';
    }

    private function becomeReady(ServerDomain $domain): void
    {
        $was = $domain->getStatus();
        $domain->setStatus('ready');
        $domain->setLastErrorCode(null);
        $this->em->flush();
        if ($was !== 'ready') {
            $this->events->publish('server_domain.connected', ['hostname' => $domain->getHostname(), 'node' => $domain->getNode()->getName()], ['nodeId' => $domain->getNode()->getId()], 'server_domain.connected:'.$domain->getId());
        }
    }

    /**
     * The wildcard certificate is issued by DNS-01: the edge needs the provider's API token (`edge.acme.dns01.set`, the token only
     * travels to nexusd). Without a Cloudflare API provider (TXT proof, manual, PowerDNS) the edge cannot answer the challenge.
     *
     * @throws JobFailure serverdomain.dns01_provider_missing
     */
    private function ensureDns01(ServerDomain $domain, Job $job): void
    {
        $provider = $this->provider($domain->getDnsProviderId());
        if ($provider === null || $provider->getType() !== 'cloudflare' || $provider->getApiToken() === null || $provider->getApiToken() === '') {
            throw new JobFailure('serverdomain.dns01_provider_missing', ['hostname' => $domain->getHostname()]);
        }
        $this->platform->call($domain->getNode(), 'edge.acme.dns01.set', [
            'provider' => 'cloudflare', 'apiToken' => $this->secrets->decrypt($provider->getApiToken()),
        ], $job->step('acme.dns01'));
    }

    /** `edge.route.set` without a service reserves the certificate: the wildcard is requested by DNS-01 */
    private function requestCertificate(ServerDomain $domain, Job $job): void
    {
        $this->platform->call($domain->getNode(), 'edge.route.set', [
            'host' => '*.'.$domain->getHostname(), 'cell' => 'p-edge', 'service' => '-', 'port' => 0,
            'tls' => ['issuer' => 'letsencrypt', 'challenge' => 'dns-01', 'wildcard' => true],
        ], $job->step('cert.request'));
    }

    private function refreshCertificate(ServerDomain $domain, \DateTimeImmutable $now, bool $becomeReady = true): void
    {
        $certs = $this->platform->call($domain->getNode(), 'edge.cert.status', ['host' => '*.'.$domain->getHostname()])['certs'] ?? [];
        $entry = $certs[0] ?? null;
        if ($entry === null) {
            $domain->setCertificate('none', $now);

            return;
        }
        $status = in_array($entry['status'] ?? '', ['pending', 'issued', 'renewing', 'failed', 'expired'], true) ? $entry['status'] : 'pending';
        $code = is_array($entry['lastError'] ?? null) ? preg_replace('/^acme\./', '', (string) ($entry['lastError']['code'] ?? 'other')) : null;
        $domain->setCertificate($status, $now, isset($entry['notAfter']) ? (string) $entry['notAfter'] : null, $code);
        if ($becomeReady && $domain->getStatus() === 'configuring') {
            if ($status === 'issued') {
                $domain->setStatus('ready');
                $this->em->flush();
                $this->events->publish('server_domain.connected', ['hostname' => $domain->getHostname(), 'node' => $domain->getNode()->getName()], ['nodeId' => $domain->getNode()->getId()], 'server_domain.connected:'.$domain->getId());
            } elseif ($status === 'failed') {
                $domain->setStatus('error');
                $domain->setLastErrorCode('serverdomain.certificate_failed');
                $this->unhealthy($domain, 'certificate');
            }
        }
    }

    private function unhealthy(ServerDomain $domain, string $reason): void
    {
        $this->events->publish('server_domain.unhealthy', ['hostname' => $domain->getHostname(), 'reason' => $reason], ['nodeId' => $domain->getNode()->getId()], 'server_domain.unhealthy:'.$domain->getId().':'.$reason.':'.date('Ymd'));
    }
}
