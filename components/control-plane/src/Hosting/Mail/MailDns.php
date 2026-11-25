<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\MailDomain;
use App\Entity\Node;
use App\Hosting\Dns\ZoneRecords;
use App\Node\PublicAddresses;
use Doctrine\ORM\EntityManagerInterface;

/** MX, SPF, DKIM and DMARC of a mail domain: the list the customer needs, and, when the zone is ours, written into it as protected records (`managedBy: mail`). */
final readonly class MailDns
{
    public function __construct(private EntityManagerInterface $em, private ZoneRecords $records, private PublicAddresses $addresses)
    {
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

    /** `v=spf1 mx` plus the public addresses of the mail server's node (`ip4:`, `ip6:`), so that the mail passes SPF even when the MX host name is unreachable for the check */
    private function spf(MailDomain $domain): string
    {
        $server = $domain->getServer();
        $nodeId = $server->getNodeId();
        $address = $this->addresses->of($server->isExternal() || $nodeId === null ? null : $this->em->find(Node::class, $nodeId));
        $parts = ['v=spf1', 'mx'];
        $address['ipv4'] === null || $parts[] = 'ip4:'.$address['ipv4'];
        $address['ipv6'] === null || $parts[] = 'ip6:'.$address['ipv6'];

        return implode(' ', [...$parts, '~all']);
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
        $zone = $this->zone($domain);
        $required = $this->required($domain);
        if ($zone === null || !$zone->isMailManaged()) {
            $domain->setDns(false, $required);

            return false;
        }
        $keys = [];
        foreach ($required as $r) {
            $tag = preg_match('/^v=[A-Za-z0-9]+/', $r['value'], $m) === 1 ? $m[0] : '';
            foreach ($this->records->all($zone) as $existing) {
                if ($existing->getName() === $r['name'] && $existing->getType() === $r['type'] && $existing->getManagedBy() === 'mail' && ($r['type'] !== 'TXT' || str_starts_with($existing->getValue(), $tag))) {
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
