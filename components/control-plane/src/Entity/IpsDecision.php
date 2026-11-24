<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A ban of an address or range (intrusion prevention). Origin `local` (detected here), `community`, `manual`, `console`. Operator view; visitor addresses are operating data. */
#[ORM\Entity]
#[ORM\Table(name: 'ips_decisions')]
#[ORM\Index(columns: ['active', 'expires_at'])]
#[ORM\Index(columns: ['created_at'])]
class IpsDecision
{
    #[ORM\Id, ORM\Column(length: 26)]
    public readonly string $id;

    /** @param array<string, string> $nodeDecisions node id => decision id of that node's engine */
    public function __construct(
        #[ORM\Column(length: 64)]
        public readonly string $target,
        #[ORM\Column(length: 12)]
        public readonly string $origin,
        #[ORM\Column(length: 60, nullable: true)]
        public readonly ?string $scenario,
        #[ORM\Column(length: 200, nullable: true)]
        public readonly ?string $reason,
        #[ORM\Column(length: 26, nullable: true)]
        public readonly ?string $nodeId,
        #[ORM\Column]
        public readonly \DateTimeImmutable $expiresAt,
        #[ORM\Column(length: 2, nullable: true)]
        public readonly ?string $country = null,
        #[ORM\Column(nullable: true)]
        public readonly ?int $asn = null,
        #[ORM\Column(length: 100, nullable: true)]
        public readonly ?string $createdBy = null,
        #[ORM\Column]
        public bool $active = true,
        #[ORM\Column(type: 'json')]
        public array $nodeDecisions = [],
        #[ORM\Column]
        public readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
    ) {
        $this->id = Wire::id();
    }

    public function isActive(?\DateTimeImmutable $now = null): bool
    {
        return $this->active && $this->expiresAt > ($now ?? new \DateTimeImmutable());
    }
}
