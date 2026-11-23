<?php

declare(strict_types=1);

namespace App\Entity;

use App\Plan\Limits;
use App\Security\InProject;
use Doctrine\ORM\Mapping as ORM;

/**
 * The hard isolation boundary below a subscription: placed on ONE node, owns the environments (each one cell).
 * `slug` is display only and renamable; nexusd never learns it (N14).
 */
#[ORM\Entity]
#[ORM\Table(name: 'projects')]
#[ORM\UniqueConstraint(columns: ['subscription_id', 'slug'])]
class Project implements InProject
{
    /** Grace period of a deletion mark (nexusd keeps the data this long) */
    public const GRACE_DAYS = 7;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** provisioning, active, suspended, quarantined, pending_deletion, error, deleting */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    /** operator, customer */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $suspendedBy = null;

    /** Status to return to when a deletion is undone */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $statusBeforeDeletion = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $purgeAfter = null;

    /** @var array{mode: string, allow: list<string>, updatedAt: string, updatedBy: string}|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $egress = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, int|float|null> $limitOverrides */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Subscription $subscription,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Node $node,
        #[ORM\Column(length: 60)]
        private string $name,
        #[ORM\Column(length: 41)]
        private string $slug,
        #[ORM\Column(enumType: Isolation::class, length: 20)]
        private Isolation $isolation = Isolation::Standard,
        #[ORM\Column(type: 'json')]
        private array $limitOverrides = [],
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function projectId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->subscription->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->subscription->getId();
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }

    public function getNode(): Node
    {
        return $this->node;
    }

    public function moveTo(Node $node): void
    {
        $this->node = $node;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    /** @param array<string, int|float|null> $limitOverrides */
    public function update(string $name, string $slug, Isolation $isolation, array $limitOverrides): void
    {
        [$this->name, $this->slug, $this->isolation, $this->limitOverrides] = [$name, $slug, $isolation, $limitOverrides];
    }

    public function getIsolation(): Isolation
    {
        return $this->isolation;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function isPendingDeletion(): bool
    {
        return $this->status === 'pending_deletion';
    }

    public function getSuspendedBy(): ?string
    {
        return $this->suspendedBy;
    }

    public function suspend(string $by): void
    {
        $this->status = 'suspended';
        $this->suspendedBy = $by;
    }

    public function resume(): void
    {
        $this->status = 'active';
        $this->suspendedBy = null;
    }

    public function markDeleted(\DateTimeImmutable $purgeAfter): void
    {
        $this->statusBeforeDeletion ??= $this->status;
        $this->status = 'pending_deletion';
        $this->purgeAfter = $purgeAfter;
    }

    public function undelete(): void
    {
        $this->status = $this->statusBeforeDeletion ?? 'active';
        $this->statusBeforeDeletion = null;
        $this->purgeAfter = null;
    }

    public function getPurgeAfter(): ?\DateTimeImmutable
    {
        return $this->purgeAfter;
    }

    /** @return array<string, int|float|null> */
    public function getLimitOverrides(): array
    {
        return $this->limitOverrides;
    }

    /** Subscription ceiling narrowed by the overrides of the project @return array<string, int|float> */
    public function effectiveLimits(): array
    {
        return Limits::effective($this->subscription->effectiveLimits(), $this->limitOverrides);
    }

    /** @return array{mode: string, allow: list<string>, updatedAt: string, updatedBy: string}|null */
    public function getEgress(): ?array
    {
        return $this->egress;
    }

    /** @param list<string> $allow */
    public function setEgress(string $mode, array $allow, string $by): void
    {
        $this->egress = ['mode' => $mode, 'allow' => $allow, 'updatedAt' => Wire::iso(new \DateTimeImmutable()), 'updatedBy' => $by];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param array<string, mixed> $usage
     * @param list<string>         $permissions
     */
    public function toArray(array $usage, array $permissions, int $environmentCount): array
    {
        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscription->getId(),
            'subscriptionName' => $this->subscription->getName(),
            'customerId' => $this->subscription->customerId(),
            'customerName' => $this->subscription->getCustomer()->getName(),
            'name' => $this->name,
            'slug' => $this->slug,
            'nodeId' => $this->node->getId(),
            'nodeName' => $this->node->getName(),
            'status' => $this->status,
            'suspendedBy' => $this->suspendedBy,
            'quarantineId' => null,
            'purgeAfter' => Wire::iso($this->purgeAfter),
            'isolation' => $this->isolation->value,
            'limits' => $this->effectiveLimits(),
            'limitOverrides' => Wire::object(array_filter($this->limitOverrides, static fn ($v) => $v !== null)),
            'usage' => $usage,
            'environmentCount' => $environmentCount,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
