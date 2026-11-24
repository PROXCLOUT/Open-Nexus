<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A time-limited loosening of a rule for a scope: owner, reason, expiry (at most 90 days), never extended by itself. */
#[ORM\Entity]
#[ORM\Table(name: 'policy_exceptions')]
class PolicyException
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** Set when the exception accepts the risk of one vulnerability (`acceptVulnerabilityRisk`) */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $cveId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $expiryNotifiedAt = null;

    public function __construct(
        #[ORM\Column(length: 60)]
        private string $ruleId,
        /** server | node | subscription | project | environment */
        #[ORM\Column(length: 12)]
        private string $scopeType,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $scopeId,
        #[ORM\Column(length: 2000)]
        private string $reason,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private User $owner,
        #[ORM\Column(length: 26)]
        private string $createdBy,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getRuleId(): string
    {
        return $this->ruleId;
    }

    public function getScopeType(): string
    {
        return $this->scopeType;
    }

    public function getScopeId(): ?string
    {
        return $this->scopeId;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCveId(): ?string
    {
        return $this->cveId;
    }

    public function forCve(?string $cveId): void
    {
        $this->cveId = $cveId;
    }

    public function revoke(): void
    {
        $this->revokedAt = new \DateTimeImmutable();
    }

    public function status(?\DateTimeImmutable $now = null): string
    {
        return $this->revokedAt !== null ? 'revoked' : ($this->expiresAt <= ($now ?? new \DateTimeImmutable()) ? 'expired' : 'active');
    }

    public function isActive(): bool
    {
        return $this->status() === 'active';
    }

    public function markNotified(): void
    {
        $this->expiryNotifiedAt = new \DateTimeImmutable();
    }

    public function wasNotified(): bool
    {
        return $this->expiryNotifiedAt !== null;
    }

    public function toArray(?string $scopeName): array
    {
        return [
            'id' => $this->id,
            'ruleId' => $this->ruleId,
            'scope' => ['type' => $this->scopeType, 'id' => $this->scopeId, 'name' => $scopeName],
            'reason' => $this->reason,
            'owner' => ['id' => $this->owner->getId(), 'email' => $this->owner->getEmail()],
            'status' => $this->status(),
            'createdBy' => $this->createdBy,
            'createdAt' => Wire::iso($this->createdAt),
            'expiresAt' => Wire::iso($this->expiresAt),
            'revokedAt' => Wire::iso($this->revokedAt),
            'cveId' => $this->cveId,
        ];
    }
}
