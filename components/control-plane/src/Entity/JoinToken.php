<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One-time token to connect a worker (nexusd-ops.md "Node verbinden"). Only its hash is stored. */
#[ORM\Entity]
#[ORM\Table(name: 'join_tokens')]
class JoinToken
{
    public const PREFIX = 'nxjt_';
    /** Max wrong proofs per join file (ADR-0029, Fehlerfälle) */
    public const MAX_ATTEMPTS = 5;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $nodeId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private int $attempts = 0;

    /** The address the join file is for (`<IP>:7701`); the control plane calls exactly this one */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $address = null;

    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(type: 'json')]
        private array $roles,
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
        #[ORM\Column(length: 255)]
        private string $createdBy,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    /** The check value the database keeps instead of the token (ADR-0029): SHA-256("nxjoin-v1" || token), 64 hex; the worker derives the same value */
    public static function hash(string $token): string
    {
        return hash('sha256', 'nxjoin-v1'.$token);
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function bind(Node $node, string $address): void
    {
        $this->nodeId = $node->getId();
        $this->address = $address;
    }

    public function getNodeId(): ?string
    {
        return $this->nodeId;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    /** Counts a wrong proof; true while another attempt is allowed */
    public function failedAttempt(): bool
    {
        return ++$this->attempts < self::MAX_ATTEMPTS;
    }

    public function usable(): bool
    {
        return !$this->isUsed() && !$this->isRevoked() && !$this->isExpired() && $this->attempts < self::MAX_ATTEMPTS;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function isUsed(): bool
    {
        return $this->usedAt !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTimeImmutable();
    }

    public function status(): string
    {
        return match (true) {
            $this->isUsed() => 'used',
            $this->isRevoked() => 'revoked',
            $this->isExpired() => 'expired',
            default => 'pending',
        };
    }

    public function revoke(): void
    {
        $this->revokedAt = new \DateTimeImmutable();
    }

    public function consume(): void
    {
        $this->usedAt = new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'roles' => $this->roles,
            'status' => $this->status(),
            'expiresAt' => Wire::iso($this->expiresAt),
            'createdAt' => Wire::iso($this->createdAt),
            'createdBy' => $this->createdBy,
            'usedAt' => Wire::iso($this->usedAt),
            'nodeId' => $this->nodeId,
        ];
    }
}
