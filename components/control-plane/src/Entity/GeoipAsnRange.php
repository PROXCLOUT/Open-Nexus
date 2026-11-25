<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** DB-IP Lite AS range (CC BY 4.0), same key scheme as `GeoipCountryRange`. */
#[ORM\Entity]
#[ORM\Table(name: 'geoip_asn')]
class GeoipAsnRange
{
    public function __construct(
        #[ORM\Id, ORM\Column(name: 'start_key', length: 32)]
        public readonly string $startKey,
        #[ORM\Column(name: 'end_key', length: 32)]
        public readonly string $endKey,
        #[ORM\Column]
        public readonly int $asn,
        #[ORM\Column(length: 200)]
        public readonly string $name,
    ) {
    }
}
