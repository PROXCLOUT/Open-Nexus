<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** DB-IP Lite country range (CC BY 4.0). Keys are 32 hex characters (16 bytes, IPv4 mapped into ::ffff:0:0/96), so a lookup is one indexed range query. Written only by `nexus:geoip:update`. */
#[ORM\Entity]
#[ORM\Table(name: 'geoip_country')]
class GeoipCountryRange
{
    public function __construct(
        #[ORM\Id, ORM\Column(name: 'start_key', length: 32)]
        public readonly string $startKey,
        #[ORM\Column(name: 'end_key', length: 32)]
        public readonly string $endKey,
        #[ORM\Column(length: 2)]
        public readonly string $country,
    ) {
    }
}
