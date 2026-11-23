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

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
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

    public function consumedBy(Node $node): void
    {
        $this->usedAt = new \DateTimeImmutable();
        $this->nodeId = $node->getId();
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
