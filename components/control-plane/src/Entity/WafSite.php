<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The own WAF choice of one website (domain); without a row the server defaults apply. The effective value is the stricter one of server floor and this choice. */
#[ORM\Entity]
#[ORM\Table(name: 'waf_sites')]
class WafSite
{
    public function __construct(
        #[ORM\Id, ORM\Column(length: 26)]
        public readonly string $domainId,
        /** off, detect, block */
        #[ORM\Column(length: 10)]
        public string $mode,
        #[ORM\Column]
        public int $paranoia,
        /** `default` or an offered CRS version */
        #[ORM\Column(length: 20)]
        public string $crsVersion = 'default',
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $updatedAt = null,
    ) {
    }
}
