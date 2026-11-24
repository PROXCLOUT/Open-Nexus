<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\DnsZone;
use App\Entity\Domain;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `Domain.dnsZoneId`: the zone (of a provider we manage, same customer) that carries a hostname: the zone of the hostname itself or of its
 * closest registrable parent (the longest matching zone name wins). Nothing is flushed here; the caller does.
 */
final readonly class DomainZones
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(string $hostname, string $customerId): ?DnsZone
    {
        $labels = explode('.', mb_strtolower($hostname));
        $candidates = [];
        for ($i = 0; $i < count($labels) - 1; ++$i) { // at least two labels: never a bare TLD
            $candidates[] = implode('.', array_slice($labels, $i));
        }
        if ($candidates === []) {
            return null;
        }
        $zones = array_filter(
            $this->em->getRepository(DnsZone::class)->findBy(['domain' => $candidates]),
            static fn (DnsZone $z) => $z->customerId() === $customerId && $z->getStatus() !== 'deleting',
        );
        usort($zones, static fn (DnsZone $a, DnsZone $b) => strlen($b->getDomain()) <=> strlen($a->getDomain()));

        return $zones[0] ?? null;
    }

    public function link(Domain $domain): void
    {
        $domain->linkZone($this->find($domain->getHostname(), $domain->customerId())?->getId());
    }

    /** A zone was created: its customer's domains below it are linked (unless a closer zone carries them) */
    public function linkZone(DnsZone $zone): void
    {
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            if ($domain->customerId() === $zone->customerId() && ($domain->getHostname() === $zone->getDomain() || str_ends_with($domain->getHostname(), '.'.$zone->getDomain()))) {
                $this->link($domain);
            }
        }
    }

    /** A zone goes away: its domains fall back to a parent zone, or to none */
    public function unlinkZone(DnsZone $zone): void
    {
        foreach ($this->em->getRepository(Domain::class)->findBy(['dnsZoneId' => $zone->getId()]) as $domain) {
            $parent = $this->find($domain->getHostname(), $domain->customerId());
            $domain->linkZone($parent === null || $parent->getId() === $zone->getId() ? null : $parent->getId());
        }
    }
}
