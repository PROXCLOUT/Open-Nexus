<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\MailDomain;
use App\Entity\Node;
use App\Entity\DnsProvider;
use App\Hosting\Dns\ExternalDns;
use App\Hosting\Dns\Lookup;
use App\Hosting\Dns\ProviderException;
use App\Hosting\Dns\ProviderSync;
use App\Hosting\Dns\ProviderZone;
use App\Hosting\Dns\ZoneReconciler;
use App\Hosting\Dns\ZoneRecords;
use App\Node\PublicAddresses;
use Doctrine\ORM\EntityManagerInterface;

/** MX, SPF, DKIM and DMARC of a mail domain: the list the customer needs, and, when the zone is ours, written into it as protected records (`managedBy: mail`). */
final readonly class MailDns
{
    public function __construct(
        private EntityManagerInterface $em,
        private ZoneRecords $records,
        private PublicAddresses $addresses,
        private Lookup $lookup,
        private ExternalDns $external,
        private ProviderSync $sync,
        private ZoneReconciler $reconciler,
    ) {
    }

    /**
     * Is the DNS of the domain ours to write? A zone of the subscription (mail-managed) or, failing that, a zone in the account of a Cloudflare provider
     * (ADR-0025) that this platform can take over. Only lookups, nothing is written.
     */
    public function manageable(MailDomain $domain): bool
    {
        $zone = $this->zone($domain);

        return $zone !== null ? $zone->isMailManaged() : $this->findAtProvider($domain) !== null;
    }

    /** Takes the Cloudflare zone of the domain into the subscription (records found there become `external`, nothing is changed there) */
    public function adopt(MailDomain $domain): ?DnsZone
    {
        $found = $this->findAtProvider($domain);
        if ($found === null) {
            return null;
        }
        [$provider, $pz] = $found;
        $zone = new DnsZone($domain->getSubscription(), $provider, $pz->name, $pz->nameservers);
        $zone->setProviderZone($pz->id, $pz->status, $pz->nameservers);
        $this->em->persist($zone);
        $this->em->flush();
        $this->reconciler->reconcile($zone);
        $zone->setStatus('active');
        $this->em->flush();

        return $zone;
    }

    /** @return array{DnsProvider, ProviderZone}|null the Cloudflare zone that carries the domain and is not yet in the platform */
    private function findAtProvider(MailDomain $domain): ?array
    {
        $labels = explode('.', $domain->getDomain());
        $providers = array_filter($this->em->getRepository(DnsProvider::class)->findAll(), static fn (DnsProvider $p) => $p->getType() === 'cloudflare' && $p->getApiToken() !== null);
        for ($i = 0; $i < count($labels) - 1; ++$i) {
            $candidate = implode('.', array_slice($labels, $i));
            if ($this->em->getRepository(DnsZone::class)->findOneBy(['domain' => $candidate]) !== null) {
                return null; // already in the platform (another subscription): not ours to write
            }
            foreach ($providers as $provider) {
                try {
                    $pz = $this->external->findZone($provider->getType(), $this->sync->token($provider), $candidate);
                } catch (ProviderException|\RuntimeException) {
                    continue;
                }
                if ($pz !== null) {
                    return [$provider, $pz];
                }
            }
        }

        return null;
    }

    /** Can mail from outside reach the server (a public address, or an external server)? Behind a Cloudflare Tunnel only web traffic arrives. */
    public function reachable(MailDomain $domain): bool
    {
        $server = $domain->getServer();
        if ($server->isExternal() || $server->getNodeId() === null) {
            return true;
        }
        $address = $this->addresses->of($this->em->find(Node::class, $server->getNodeId()));

        return $address['ipv4'] !== null || $address['ipv6'] !== null;
    }

    /** @return array{relayed: bool, include: string|null} the server sends through a smarthost; `include` is the SPF include of known providers */
    public function relay(MailDomain $domain): array
    {
        $relay = $domain->getServer()->getRelay();

        return ['relayed' => $relay['mode'] === 'smarthost', 'include' => $relay['mode'] === 'smarthost' ? MailSpf::relayInclude($relay['host']) : null];
    }

    /** The SPF record found now (zone records first, else public DNS) */
    public function currentSpf(MailDomain $domain): ?string
    {
        $zone = $this->zone($domain);
        foreach ($zone === null ? [] : $this->records->all($zone) as $r) {
            if ($r->getName() === $domain->getDomain() && $r->getType() === 'TXT' && str_starts_with($r->getValue(), 'v=spf1')) {
                return $r->getValue();
            }
        }
        foreach ($this->lookup->records($domain->getDomain(), 'TXT') as $v) {
            if (str_starts_with($v, 'v=spf1')) {
                return $v;
            }
        }

        return null;
    }

    /**
     * What publishing would do per required record.
     *
     * @return list<array{type: string, name: string, value: string, action: string}> action: create, update, unchanged, merge (SPF taken over from the existing one), skipped_unreachable
     */
    public function plan(MailDomain $domain): array
    {
        $zone = $this->zone($domain);
        $existing = $zone === null ? [] : $this->records->all($zone);
        $out = [];
        foreach ($this->required($domain) as $r) {
            $tag = preg_match('/^v=[A-Za-z0-9]+/', $r['value'], $m) === 1 ? $m[0] : '';
            $same = array_values(array_filter($existing, static fn (DnsRecord $e) => $e->getName() === $r['name'] && $e->getType() === $r['type'] && ($r['type'] !== 'TXT' || str_starts_with($e->getValue(), $tag))));
            $action = match (true) {
                $r['type'] === 'MX' && !$this->reachable($domain) => 'skipped_unreachable',
                $same === [] => $tag === 'v=spf1' && $this->currentSpf($domain) !== null ? 'merge' : 'create',
                $same[0]->getValue() === $r['value'] => 'unchanged',
                $tag === 'v=spf1' => 'merge',
                default => 'update',
            };
            $out[] = ['type' => $r['type'], 'name' => $r['name'], 'value' => $r['value'], 'action' => $action];
        }

        return $out;
    }

    /** The zone of the domain (or of a parent domain) in the same subscription */
    public function zone(MailDomain $domain): ?DnsZone
    {
        $best = null;
        foreach ($this->em->getRepository(DnsZone::class)->findBy(['subscription' => $domain->getSubscription()]) as $zone) {
            $name = $zone->getDomain();
            if (($domain->getDomain() === $name || str_ends_with($domain->getDomain(), '.'.$name)) && ($best === null || strlen($name) > strlen($best->getDomain()))) {
                $best = $zone;
            }
        }

        return $best?->getStatus() === 'active' ? $best : null;
    }

    /**
     * @return list<array{type: string, name: string, value: string, ttl: int|null, priority: int|null}> `SettingsDnsRecord` with full names
     */
    public function required(MailDomain $domain): array
    {
        $name = $domain->getDomain();
        $dkim = $domain->getDkim();
        $spf = $this->spf($domain);
        $list = [
            ['type' => 'MX', 'name' => $name, 'value' => $domain->getServer()->getHostname(), 'ttl' => 3600, 'priority' => 10],
            ['type' => 'TXT', 'name' => $name, 'value' => $spf, 'ttl' => 3600, 'priority' => null],
            ['type' => 'TXT', 'name' => '_dmarc.'.$name, 'value' => 'v=DMARC1; p='.$domain->getDmarcPolicy().'; rua=mailto:postmaster@'.$name, 'ttl' => 3600, 'priority' => null],
        ];
        $dkim['publicKey'] === '' || $list[] = ['type' => 'TXT', 'name' => self::dkimName($domain), 'value' => $dkim['dnsValue'], 'ttl' => 3600, 'priority' => null];

        return $list;
    }

    /**
     * `v=spf1 mx` plus the public addresses of the mail server's node (`ip4:`, `ip6:`), plus the include of the relay when the server sends through one;
     * an existing SPF record is merged (its includes stay, no second record, at most 10 lookups).
     */
    public function spf(MailDomain $domain): string
    {
        $server = $domain->getServer();
        $nodeId = $server->getNodeId();
        $address = $this->addresses->of($server->isExternal() || $nodeId === null ? null : $this->em->find(Node::class, $nodeId));
        $wanted = ['mx'];
        $address['ipv4'] === null || $wanted[] = 'ip4:'.$address['ipv4'];
        $address['ipv6'] === null || $wanted[] = 'ip6:'.$address['ipv6'];
        $relay = $this->relay($domain);
        $relay['include'] === null || $wanted[] = $relay['include'];

        return MailSpf::merge($this->currentSpf($domain), $wanted)['value'];
    }

    /** Full DNS name of the DKIM record (nexusd may answer relative to the domain) */
    public static function dkimName(MailDomain $domain): string
    {
        $name = rtrim((string) $domain->getDkim()['dnsName'], '.');

        return $name === $domain->getDomain() || str_ends_with($name, '.'.$domain->getDomain()) ? $name : $name.'.'.$domain->getDomain();
    }

    /**
     * Writes the required records into the zone (replacing earlier ones of the mail module for the same name and type); without a managed zone nothing is written.
     *
     * @return bool whether the DNS is ours
     */
    public function publish(MailDomain $domain, ?string $requestId = null, ?string $jobId = null): bool
    {
        $zone = $this->zone($domain) ?? $this->adopt($domain); // a Cloudflare zone of the account is taken over first: its SPF is then known
        $required = $this->required($domain); // the SPF merges what is there now
        if ($zone === null || !$zone->isMailManaged()) {
            $domain->setDns(false, $required);

            return false;
        }
        $keys = [];
        foreach ($required as $r) {
            if ($r['type'] === 'MX' && !$this->reachable($domain)) {
                continue; // no MX to a host that nobody can reach (behind a tunnel): the check explains it
            }
            $tag = preg_match('/^v=[A-Za-z0-9]+/', $r['value'], $m) === 1 ? $m[0] : '';
            foreach ($this->records->all($zone) as $existing) {
                // SPF: whoever made the old record (it is merged into ours) it goes, there must never be two; locked records stay
                $spf = $tag === 'v=spf1' && $existing->getType() === 'TXT' && str_starts_with($existing->getValue(), 'v=spf1');
                if ($existing->getName() === $r['name'] && $existing->getType() === $r['type'] && !$existing->isLocked() && ($existing->getManagedBy() === 'mail' || $spf) && ($r['type'] !== 'TXT' || str_starts_with($existing->getValue(), $tag))) {
                    $this->em->remove($existing);
                }
            }
            $this->em->flush();
            $this->records->add($zone, $r['name'], $r['type'], $r['value'], $r['ttl'], ['priority' => $r['priority']], 'mail');
            $keys[$r['name'].'|'.$r['type']] = [$r['name'], $r['type']];
        }
        $this->em->flush();
        $this->records->push($zone, array_values($keys), $requestId, $jobId);
        $domain->setDns(true, $required);

        return true;
    }

    /** Removes the mail records of the domain from the zone (mail module records only) */
    public function unpublish(MailDomain $domain, ?string $requestId = null): void
    {
        $zone = $this->zone($domain);
        if ($zone === null) {
            return;
        }
        $keys = [];
        foreach ($this->records->all($zone) as $r) {
            if ($r->getManagedBy() === 'mail' && ($r->getName() === $domain->getDomain() || str_ends_with($r->getName(), '.'.$domain->getDomain()))) {
                $keys[$r->getName().'|'.$r->getType()] = [$r->getName(), $r->getType()];
                $this->em->remove($r);
            }
        }
        $this->em->flush();
        $keys === [] || $this->records->push($zone, array_values($keys), $requestId);
    }

    /** @return list<DnsRecord> */
    public function mailRecords(DnsZone $zone): array
    {
        return array_values(array_filter($this->records->all($zone), static fn (DnsRecord $r) => $r->getManagedBy() === 'mail'));
    }
}
