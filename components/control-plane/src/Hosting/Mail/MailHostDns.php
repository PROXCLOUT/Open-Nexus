<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\MailServer;
use App\Entity\Node;
use App\Hosting\Dns\ZoneRecords;
use App\Node\PublicAddresses;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A and AAAA of the mail host name (`mail.example.org` → public address of the server), written into our zone when there is one.
 * The records are **DNS only** (`proxied: false`): a Cloudflare proxy does not carry SMTP or IMAP, and the tunnel is for web traffic only.
 */
final readonly class MailHostDns
{
    public function __construct(private EntityManagerInterface $em, private ZoneRecords $records, private PublicAddresses $addresses)
    {
    }

    /** The zone (any subscription) the host name lives in: the longest matching active zone that lets the mail module write */
    public function zone(string $hostname): ?DnsZone
    {
        $best = null;
        foreach ($this->em->getRepository(DnsZone::class)->findAll() as $zone) {
            $name = $zone->getDomain();
            if ($zone->getStatus() === 'active' && $zone->isMailManaged() && ($hostname === $name || str_ends_with($hostname, '.'.$name)) && ($best === null || strlen($name) > strlen($best->getDomain()))) {
                $best = $zone;
            }
        }

        return $best;
    }

    /** @return bool whether our DNS holds the host name (records written) */
    public function publish(MailServer $server, ?string $requestId = null): bool
    {
        $nodeId = $server->getNodeId();
        $node = $nodeId === null ? null : $this->em->find(Node::class, $nodeId);
        $zone = $server->isExternal() ? null : $this->zone($server->getHostname());
        if ($zone === null) {
            return false;
        }
        $address = $this->addresses->of($node);
        $host = $server->getHostname();
        $keys = [];
        foreach ([['A', $address['ipv4']], ['AAAA', $address['ipv6']]] as [$type, $value]) {
            foreach ($this->records->all($zone) as $existing) {
                $existing->getName() === $host && $existing->getType() === $type && $existing->getManagedBy() === 'mail' && $this->em->remove($existing);
            }
            $this->em->flush();
            $value === null || $this->records->add($zone, $host, $type, $value, 300, ['proxied' => false], 'mail');
            $keys[] = [$host, $type];
        }
        $this->em->flush();
        $this->records->push($zone, $keys, $requestId);

        return true;
    }

    /** @return list<DnsRecord> */
    public function recordsOf(MailServer $server): array
    {
        $zone = $this->zone($server->getHostname());

        return $zone === null ? [] : array_values(array_filter($this->records->all($zone), static fn (DnsRecord $r) => $r->getManagedBy() === 'mail' && $r->getName() === $server->getHostname()));
    }
}
