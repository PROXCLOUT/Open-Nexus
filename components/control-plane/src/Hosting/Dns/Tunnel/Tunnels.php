<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Tunnel;

use App\Api\ProblemException;
use App\Entity\DnsProvider;
use App\Entity\DnsRecord;
use App\Entity\DnsTunnel;
use App\Entity\DnsTunnelHostname;
use App\Entity\DnsZone;
use App\Hosting\Dns\ProviderException;
use App\Hosting\Dns\ProviderSync;
use App\Hosting\Dns\ZoneRecords;
use App\Entity\Job as JobEntity;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Cloudflare Tunnel hostnames (ADR-0025 §6). A hostname needs two separate settings that are written and watched separately:
 * the DNS record `CNAME host → <uuid>.cfargotunnel.com` (origin `ingress`, through the zone's provider) and the route `{hostname, service}` in the
 * tunnel configuration. Nothing existing is overwritten: another record at the name, another route for the hostname or a hostname that belongs to
 * another tunnel stops the assignment. Routes of others in the tunnel configuration and the catch-all rule stay as they are.
 */
final readonly class Tunnels
{
    public const DEFAULT_SERVICE = 'http://127.0.0.1:18080';

    public function __construct(private EntityManagerInterface $em, private TunnelApi $api, private ProviderSync $sync, private ZoneRecords $records)
    {
    }

    /** @return list<DnsProvider> the Cloudflare accounts with an account id (their token must carry the Cloudflare Tunnel permission) */
    public function providers(?string $id = null): array
    {
        return array_values(array_filter($this->em->getRepository(DnsProvider::class)->findBy($id === null ? [] : ['id' => $id]), static fn (DnsProvider $p) => $p->getType() === 'cloudflare' && $p->getAccountId() !== null && $p->getApiToken() !== null));
    }

    /** Reads the tunnels of the account: new ones are added, known ones refreshed, vanished ones become `unknown`. @return int tunnels seen */
    public function discover(DnsProvider $provider): int
    {
        $found = $this->api->tunnels($provider->getType(), $this->sync->token($provider), (string) $provider->getAccountId());
        $seen = [];
        foreach ($found as $t) {
            $row = $this->em->getRepository(DnsTunnel::class)->findOneBy(['provider' => $provider, 'tunnelId' => $t->id]) ?? new DnsTunnel($provider, $t->id, $t->name);
            $this->em->persist($row);
            $row->observed($t->name, $t->status);
            $seen[$t->id] = true;
        }
        foreach ($this->em->getRepository(DnsTunnel::class)->findBy(['provider' => $provider]) as $row) {
            isset($seen[$row->getTunnelId()]) || $row->markUnknown();
        }
        $this->em->flush();

        return count($found);
    }

    /** Reads the state of the tunnel and of each hostname's two settings; changes nothing at Cloudflare */
    public function check(DnsTunnel $tunnel): void
    {
        $provider = $tunnel->getProvider();
        try {
            $token = $this->sync->token($provider);
            $account = (string) $provider->getAccountId();
            foreach ($this->api->tunnels($provider->getType(), $token, $account) as $t) {
                $t->id === $tunnel->getTunnelId() && $tunnel->observed($t->name, $t->status);
            }
            $ingress = $this->api->tunnelConfiguration($provider->getType(), $token, $account, $tunnel->getTunnelId())['ingress'] ?? [];
        } catch (ProviderException $e) {
            $tunnel->failed($e->getMessage());
            foreach ($this->hostnames($tunnel) as $h) {
                $h->checked($e->getMessage());
            }
            $this->em->flush();

            return;
        }
        foreach ($this->hostnames($tunnel) as $h) {
            $record = $h->getDnsRecordId() === null ? null : $this->em->find(DnsRecord::class, $h->getDnsRecordId());
            $h->setDns($record === null ? 'missing' : ($record->getDrift() !== null ? 'drift' : ($record->getValue() === $tunnel->cnameTarget() ? 'ok' : 'drift')));
            $rule = $this->route($ingress, $h->getHostname());
            $h->setIngress($rule === null ? 'missing' : ($rule['service'] === $h->getService() ? 'ok' : 'drift'));
            $h->checked();
        }
        $this->em->flush();
    }

    /**
     * Everything that must hold before a hostname may be assigned (also used for the plan).
     *
     * @return array{zone: DnsZone, adopt: DnsRecord|null} `adopt`: the record already points to this tunnel
     *
     * @throws ProblemException `dns.tunnel_zone_missing`, `dns.tunnel_zone_account`, `dns.tunnel_hostname_assigned`, `dns.tunnel_hostname_in_use`, `dns.tunnel_dns_conflict`, `dns.tunnel_route_conflict`
     */
    public function guard(DnsTunnel $tunnel, string $hostname, string $service): array
    {
        $zone = $this->zoneOf($hostname) ?? throw new ProblemException(422, 'dns.tunnel_zone_missing', ['hostname' => $hostname]);
        $account = $tunnel->getProvider()->getAccountId();
        ($zone->getProvider()->getType() === 'cloudflare' && $account !== null && $zone->getProvider()->getAccountId() === $account) || throw new ProblemException(422, 'dns.tunnel_zone_account', ['hostname' => $hostname]);

        $known = $this->em->getRepository(DnsTunnelHostname::class)->findOneBy(['hostname' => $hostname]);
        if ($known !== null) {
            throw ProblemException::conflict($known->getTunnel()->getId() === $tunnel->getId() ? 'dns.tunnel_hostname_assigned' : 'dns.tunnel_hostname_in_use', ['hostname' => $hostname]);
        }
        $adopt = null;
        foreach ($this->records->all($zone) as $r) {
            if ($r->getName() !== $hostname) {
                continue;
            }
            if ($r->getType() === 'CNAME' && $r->getValue() === $tunnel->cnameTarget()) {
                $adopt = $r;
                continue;
            }
            throw ProblemException::conflict(str_ends_with($r->getValue(), '.cfargotunnel.com') ? 'dns.tunnel_hostname_in_use' : 'dns.tunnel_dns_conflict', ['hostname' => $hostname, 'type' => $r->getType()]);
        }
        try {
            $token = $this->sync->token($tunnel->getProvider());
            foreach ($this->em->getRepository(DnsTunnel::class)->findBy(['provider' => $tunnel->getProvider()]) as $other) {
                $ingress = $this->api->tunnelConfiguration('cloudflare', $token, (string) $account, $other->getTunnelId())['ingress'] ?? [];
                $rule = $this->route($ingress, $hostname);
                if ($rule === null) {
                    continue;
                }
                $other->getId() === $tunnel->getId() && $rule['service'] === $service || throw ProblemException::conflict($other->getId() === $tunnel->getId() ? 'dns.tunnel_route_conflict' : 'dns.tunnel_hostname_in_use', ['hostname' => $hostname]);
            }
        } catch (ProviderException $e) {
            throw $e->toProblem();
        }

        return ['zone' => $zone, 'adopt' => $adopt];
    }

    /** The job `dns.tunnel_assign`: the DNS record, then the route; each step finds what is already there (a retried job changes nothing twice) */
    public function assign(DnsTunnelHostname $h, JobEntity $job): void
    {
        $tunnel = $h->getTunnel();
        $zone = $h->getZone();
        $provider = $tunnel->getProvider();
        $this->guarded($h, function () use ($h, $tunnel, $zone, $provider, $job): void {
            $name = $h->getHostname();
            $here = array_values(array_filter($this->records->all($zone), static fn (DnsRecord $r) => $r->getName() === $name));
            if ($here === []) {
                $record = $this->records->add($zone, $name, 'CNAME', $tunnel->cnameTarget(), 300, ['proxied' => true], 'ingress');
                $this->em->flush();
                $this->records->push($zone, [[$name, 'CNAME']], $job->step('dns'), $job->getId());
                $h->setDns('ok', $record->getId());
            } elseif (count($here) === 1 && $here[0]->getType() === 'CNAME' && $here[0]->getValue() === $tunnel->cnameTarget()) {
                $h->setDns('ok', $here[0]->getId()); // already ours (an earlier attempt): nothing to write
            } else {
                throw new JobFailure('dns.tunnel_dns_conflict');
            }
            $this->em->flush();

            $token = $this->sync->token($provider);
            $config = $this->api->tunnelConfiguration($provider->getType(), $token, (string) $provider->getAccountId(), $tunnel->getTunnelId());
            $ingress = $config['ingress'] ?? [];
            $rule = $this->route($ingress, $name);
            if ($rule === null) {
                $new = ['hostname' => $name, 'service' => $h->getService()];
                $catchAll = array_key_last(array_filter($ingress, static fn (mixed $r) => is_array($r) && !isset($r['hostname'])));
                $config['ingress'] = $catchAll === null ? [...$ingress, $new, ['service' => 'http_status:404']] : [...array_slice($ingress, 0, $catchAll), $new, ...array_slice($ingress, $catchAll)];
                $this->api->putTunnelConfiguration($provider->getType(), $token, (string) $provider->getAccountId(), $tunnel->getTunnelId(), $config);
            } elseif ($rule['service'] !== $h->getService()) {
                throw new JobFailure('dns.tunnel_route_conflict');
            }
            $h->setIngress('ok');
            $h->checked();
        });
    }

    /** The job `dns.tunnel_unassign`: removes the route of this hostname and the platform's own CNAME; foreign routes and records stay */
    public function unassign(DnsTunnelHostname $h, JobEntity $job): void
    {
        $tunnel = $h->getTunnel();
        $provider = $tunnel->getProvider();
        $this->guarded($h, function () use ($h, $tunnel, $provider, $job): void {
            $token = $this->sync->token($provider);
            $account = (string) $provider->getAccountId();
            $config = $this->api->tunnelConfiguration($provider->getType(), $token, $account, $tunnel->getTunnelId());
            $ingress = $config['ingress'] ?? [];
            $keep = array_values(array_filter($ingress, fn (mixed $r) => !(is_array($r) && ($r['hostname'] ?? null) === $h->getHostname() && ($r['service'] ?? null) === $h->getService())));
            if (count($keep) !== count($ingress)) {
                $config['ingress'] = $keep;
                $this->api->putTunnelConfiguration($provider->getType(), $token, $account, $tunnel->getTunnelId(), $config);
            }
            $record = $h->getDnsRecordId() === null ? null : $this->em->find(DnsRecord::class, $h->getDnsRecordId());
            if ($record !== null && $record->getManagedBy() === 'ingress') {
                $record->getProviderRecordId() === null || $h->getZone()->manageProviderId($record->getProviderRecordId());
                $this->em->remove($record);
                $this->em->flush();
                $this->records->push($h->getZone(), [[$h->getHostname(), 'CNAME']], $job->step('dns'), $job->getId());
            }
            $this->em->remove($h);
            $this->em->flush();
        });
    }

    /** @return list<DnsTunnelHostname> */
    public function hostnames(DnsTunnel $tunnel): array
    {
        return $this->em->getRepository(DnsTunnelHostname::class)->findBy(['tunnel' => $tunnel], ['hostname' => 'ASC']);
    }

    /** The longest active zone that contains the hostname */
    private function zoneOf(string $hostname): ?DnsZone
    {
        $best = null;
        foreach ($this->em->getRepository(DnsZone::class)->findBy(['status' => 'active']) as $zone) {
            $d = $zone->getDomain();
            ($hostname === $d || str_ends_with($hostname, '.'.$d)) && ($best === null || strlen($d) > strlen($best->getDomain())) && $best = $zone;
        }

        return $best;
    }

    /** @param list<mixed> $ingress @return array<string, mixed>|null the route of a hostname */
    private function route(array $ingress, string $hostname): ?array
    {
        foreach ($ingress as $rule) {
            if (is_array($rule) && strtolower((string) ($rule['hostname'] ?? '')) === $hostname) {
                return $rule + ['service' => ''];
            }
        }

        return null;
    }

    /** Provider errors of a step become `JobFailure` with the problem code and are kept on the hostname */
    private function guarded(DnsTunnelHostname $h, \Closure $steps): void
    {
        try {
            $steps();
        } catch (ProviderException $e) {
            $h->failed($e->getMessage());
            $this->em->flush();
            throw new JobFailure($e->getMessage(), $e->providerCode === null ? [] : ['providerCode' => $e->providerCode], $e->retryable());
        } catch (JobFailure $e) {
            $h->failed($e->errorCode);
            $this->em->flush();
            throw $e;
        }
    }
}
