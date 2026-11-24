<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A write-only secret of an integration (AES-256-GCM via `Secrets`); never leaves the control plane in any response. */
#[ORM\Entity]
#[ORM\Table(name: 'integration_secrets')]
#[ORM\UniqueConstraint(columns: ['integration_id', 'name'])]
class IntegrationSecret
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $integrationId,
        #[ORM\Column(length: 32)]
        public string $name,
        #[ORM\Column(type: 'text')]
        public string $valueEnc,
    ) {
        $this->id = Wire::id();
        $this->updatedAt = new \DateTimeImmutable();
    }
}
