<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The two ways an operator reaches customer data (contracts/support-access.md): a support grant (`kind: grant`: own identity, content types, at most 24 h)
 * and "view as customer" (`kind: impersonation`: a session as the target user, at most 60 min). One table, so the customer sees one list.
 */
#[ORM\Entity]
#[ORM\Table(name: 'support_access')]
#[ORM\Index(columns: ['subscription_id', 'status'])]
class SupportAccess
{
    public const GRANT = 'grant';
    public const IMPERSONATION = 'impersonation';

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** grant: pending | active | expired | revoked; impersonation: pending_approval | active | ended | expired | revoked | denied */
    #[ORM\Column(length: 20)]
    private string $status;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $revokedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column]
    private int $useCount = 0;

    /** impersonation: sha256 of the bearer token */
    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $tokenHash = null;

    /** @param list<string> $contentTypes */
    public function __construct(
        #[ORM\Column(length: 12)]
        private string $kind,
        /** grants: the subscription; impersonations: null (visible in every subscription the target belongs to) */
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Subscription $subscription,
        #[ORM\Column(length: 12)]
        private string $scopeType,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $scopeId,
        #[ORM\Column(length: 1000)]
        private string $reason,
        #[ORM\Column(type: 'json')]
        private array $contentTypes,
        #[ORM\Column(length: 10)]
        private string $grantedByType,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private User $grantedBy,
        #[ORM\Column]
        private int $durationMinutes,
        string $status,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true)]
        private ?User $grantee = null,
        /** impersonation: view | act */
        #[ORM\Column(length: 4, nullable: true)]
        private ?string $mode = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true)]
        private ?User $operator = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true)]
        private ?User $targetUser = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->status = $status;
        $this->expiresAt = $this->createdAt->modify("+{$durationMinutes} minutes");
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isImpersonation(): bool
    {
        return $this->kind === self::IMPERSONATION;
    }

    public function getSubscription(): ?Subscription
    {
        return $this->subscription;
    }

    public function getScopeType(): string
    {
        return $this->scopeType;
    }

    public function getScopeId(): ?string
    {
        return $this->scopeId;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** @return list<string> */
    public function getContentTypes(): array
    {
        return $this->contentTypes;
    }

    public function getGrantedBy(): User
    {
        return $this->grantedBy;
    }

    public function getGrantedByType(): string
    {
        return $this->grantedByType;
    }

    public function getGrantee(): ?User
    {
        return $this->grantee;
    }

    public function getMode(): ?string
    {
        return $this->mode;
    }

    public function isActing(): bool
    {
        return $this->mode === 'act';
    }

    public function getOperator(): ?User
    {
        return $this->operator;
    }

    public function getTargetUser(): ?User
    {
        return $this->targetUser;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getDurationMinutes(): int
    {
        return $this->durationMinutes;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setTokenHash(string $hash): void
    {
        $this->tokenHash = $hash;
    }

    /** The status as of now: an `active` entry past its expiry is `expired` */
    public function effectiveStatus(?\DateTimeImmutable $now = null): string
    {
        return $this->status === 'active' && $this->expiresAt <= ($now ?? new \DateTimeImmutable()) ? 'expired' : $this->status;
    }

    public function isActive(?\DateTimeImmutable $now = null): bool
    {
        return $this->effectiveStatus($now) === 'active';
    }

    /** The clock starts with the approval (a pending entry has no running deadline yet) */
    public function activate(): void
    {
        $this->status = 'active';
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify("+{$this->durationMinutes} minutes");
    }

    public function end(string $status, string $by): void
    {
        $this->status = $status;
        $this->endedAt = new \DateTimeImmutable();
        $this->revokedBy = $by;
    }

    public function markExpired(): void
    {
        $this->status = 'expired';
        $this->endedAt ??= new \DateTimeImmutable();
    }

    public function used(): void
    {
        ++$this->useCount;
        $this->lastUsedAt = new \DateTimeImmutable();
    }

    public function remainingSeconds(): int
    {
        return max(0, $this->expiresAt->getTimestamp() - time());
    }

    /** `SupportAccessGrant` (the list of the customer) */
    public function toGrantArray(): array
    {
        $by = $this->grantedBy;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'impersonation' => $this->isImpersonation() ? [
                'mode' => $this->mode,
                'targetUserId' => $this->targetUser?->getId(),
                'targetName' => $this->targetUser?->getName(),
                'operatorName' => $this->operator?->getName(),
                'status' => $this->effectiveStatus(),
            ] : null,
            'subscriptionId' => $this->subscription?->getId() ?? '',
            'scope' => ['type' => $this->scopeType, 'id' => $this->scopeId, 'name' => $this->subscription?->getName()],
            'reason' => $this->reason,
            'contentTypes' => $this->contentTypes,
            'status' => $this->isImpersonation() ? match ($this->effectiveStatus()) {
                'pending_approval' => 'pending', 'ended', 'denied' => 'revoked', default => $this->effectiveStatus(),
            } : $this->effectiveStatus(),
            'grantedBy' => ['type' => $this->grantedByType, 'id' => $by->getId(), 'email' => $by->getEmail()],
            'grantee' => $this->grantee === null ? null : ['id' => $this->grantee->getId(), 'email' => $this->grantee->getEmail()],
            'createdAt' => Wire::iso($this->createdAt),
            'expiresAt' => Wire::iso($this->expiresAt),
            'revokedAt' => in_array($this->status, ['revoked', 'denied'], true) ? Wire::iso($this->endedAt) : null,
            'revokedBy' => $this->revokedBy,
            'lastUsedAt' => Wire::iso($this->lastUsedAt),
            'useCount' => $this->useCount,
        ];
    }

    /** `Impersonation` */
    public function toImpersonationArray(): array
    {
        $target = $this->targetUser;
        $customer = null;
        foreach ($target?->getMemberships() ?? [] as $m) {
            $customer ??= $m->getCustomer() ?? $m->getSubscription()?->getCustomer();
        }

        return [
            'id' => $this->id,
            'status' => $this->effectiveStatus(),
            'mode' => $this->mode,
            'expiresAt' => Wire::iso($this->expiresAt),
            'startedAt' => Wire::iso($this->createdAt),
            'endedAt' => Wire::iso($this->endedAt),
            'reason' => $this->reason,
            'operator' => ['id' => $this->operator?->getId(), 'name' => $this->operator?->getName()],
            'target' => ['userId' => $target?->getId(), 'name' => $target?->getName(), 'email' => $target?->getEmail(), 'customerId' => $customer?->getId(), 'customerName' => $customer?->getName()],
        ];
    }
}
