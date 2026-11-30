<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A single-use, time-limited link to set a password: `invite` (new account or invitation) or `reset` (forgotten / set by an operator).
 * Bound to one user and one purpose. Only the SHA-256 of the token is stored; the token itself exists once, in the link.
 */
#[ORM\Entity]
#[ORM\Table(name: 'password_links')]
class PasswordLink
{
    public const INVITE = 'invite';
    public const RESET = 'reset';
    public const DEFAULT_HOURS = 72;
    public const MIN_HOURS = 1;
    public const MAX_HOURS = 336; // 14 days

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 10)]
        private string $purpose,
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
        int $hours,
        /** who created it: a user id, or null for the self-service "forgot password" */
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $createdBy = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = new \DateTimeImmutable("+{$hours} hours");
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getCreatedBy(): ?string
    {
        return $this->createdBy;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsable(): bool
    {
        return $this->usedAt === null && $this->revokedAt === null && $this->expiresAt > new \DateTimeImmutable();
    }

    public function use(): void
    {
        $this->usedAt = new \DateTimeImmutable();
    }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable();
    }
}
