<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A token of a service account (`nxsa_…`): only the prefix and the SHA-256 hash are stored. */
#[ORM\Entity]
#[ORM\Table(name: 'service_account_tokens')]
#[ORM\UniqueConstraint(columns: ['token_hash'])]
#[ORM\Index(columns: ['service_account_id'])]
class ServiceAccountToken
{
    #[ORM\Id, ORM\Column(length: 26)]
    public string $id;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(length: 45, nullable: true)]
    public ?string $lastUsedIp = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $reminderSentAt = null;

    public function __construct(
        #[ORM\Column(length: 26)]
        public string $serviceAccountId,
        #[ORM\Column(length: 80)]
        public string $name,
        #[ORM\Column(length: 16)]
        public string $prefix,
        #[ORM\Column(length: 64)]
        public string $tokenHash,
        #[ORM\Column]
        public \DateTimeImmutable $expiresAt,
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $rotationReminderAt,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function status(): string
    {
        return match (true) {
            $this->revokedAt !== null => 'revoked',
            $this->expiresAt <= new \DateTimeImmutable() => 'expired',
            default => 'active',
        };
    }
}
