<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A KI key (`nxai_…`) of a subscription for the gateway; only the SHA-256 is stored, the key itself is shown once. */
#[ORM\Entity]
#[ORM\Table(name: 'ai_keys')]
#[ORM\Index(columns: ['subscription_id'])]
class AiKey implements Scoped
{
    public const PREFIX = 'nxai_';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 10)]
    private string $status = 'active';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        private string $customerId,
        #[ORM\Column(length: 26)]
        private string $subscriptionId,
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 12)]
        private string $prefix,
        #[ORM\Column(length: 64, unique: true)]
        private string $keyHash,
        #[ORM\Column(length: 180)]
        private string $createdBy,
        #[ORM\Column(nullable: true)]
        private ?\DateTimeImmutable $expiresAt = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function isUsable(): bool
    {
        return $this->status === 'active' && ($this->expiresAt === null || $this->expiresAt > new \DateTimeImmutable());
    }

    public function revoke(): void
    {
        $this->status = 'revoked';
    }

    public function touch(): void
    {
        $this->lastUsedAt = new \DateTimeImmutable();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'prefix' => $this->prefix,
            'status' => $this->status === 'active' && !$this->isUsable() ? 'expired' : $this->status,
            'createdBy' => $this->createdBy,
            'createdAt' => Wire::iso($this->createdAt),
            'lastUsedAt' => Wire::iso($this->lastUsedAt),
            'expiresAt' => Wire::iso($this->expiresAt),
        ];
    }
}
