<?php

declare(strict_types=1);

namespace App\Entity;

use App\Plan\Access;
use App\Plan\Limits;
use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** A booked service plan: the permission, quota and billing boundary (the ceiling). Cells belong to the environments of its projects, not to the subscription. */
#[ORM\Entity]
#[ORM\Table(name: 'subscriptions')]
#[ORM\Index(columns: ['customer_id'])]
class Subscription implements Scoped
{
    /** provisioning, active, suspended, error, deleting */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    /** operator, customer: who suspended it (a customer suspension is lifted with the customer) */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $suspendedBy = null;

    /** @var array<string, mixed>|null see App\Security\SecuritySettings; null = the defaults of the tier */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $securitySettings = null;

    /** @var array<string, bool>|null overrides of the plan's access switches (ssh, files, terminal, cron) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $accessOverrides = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, int|float|null> $limitOverrides */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Customer $customer,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private ServicePlan $plan,
        #[ORM\Column(length: 60)]
        private string $name,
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

    public function customerId(): string
    {
        return $this->customer->getId();
    }

    public function subscriptionId(): ?string
    {
        return $this->id;
    }

    public function getCustomer(): Customer
    {
        return $this->customer;
    }

    public function getPlan(): ServicePlan
    {
        return $this->plan;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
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

    public function changePlan(ServicePlan $plan): void
    {
        $this->plan = $plan;
    }

    /** @return array<string, int|float|null> */
    public function getLimitOverrides(): array
    {
        return $this->limitOverrides;
    }

    /** @param array<string, int|float|null> $overrides */
    public function setLimitOverrides(array $overrides): void
    {
        $this->limitOverrides = $overrides;
    }

    /** @return array<string, bool> */
    public function getAccessOverrides(): array
    {
        return $this->accessOverrides ?? [];
    }

    /** @param array<string, bool> $overrides */
    public function setAccessOverrides(array $overrides): void
    {
        $this->accessOverrides = $overrides;
    }

    /** Effective access switches: the plan's, overlaid with the overrides @return array<string, bool> */
    public function effectiveAccess(): array
    {
        return Access::effective($this->plan->getAccess(), $this->accessOverrides);
    }

    /** @return array<string, mixed>|null */
    public function getSecuritySettings(): ?array
    {
        return $this->securitySettings;
    }

    /** @param array<string, mixed> $settings */
    public function setSecuritySettings(array $settings): void
    {
        $this->securitySettings = $settings;
    }

    /** Plan limits overlaid with the overrides @return array<string, int|float> */
    public function effectiveLimits(): array
    {
        return Limits::effective($this->plan->getLimits(), $this->limitOverrides);
    }

    /**
     * @param array<string, mixed> $usage
     * @param list<string>         $permissions
     */
    public function toArray(array $usage, array $permissions, int $projectCount): array
    {
        return [
            'id' => $this->id,
            'customerId' => $this->customer->getId(),
            'customerName' => $this->customer->getName(),
            'planId' => $this->plan->getId(),
            'planName' => $this->plan->getName(),
            'name' => $this->name,
            'status' => $this->status,
            'suspendedBy' => $this->suspendedBy,
            'isolation' => $this->isolation->value,
            'securityTier' => $this->plan->getSecurityTier(),
            'projectCount' => $projectCount,
            'billingStatus' => null, // only with an active billing connector
            'limits' => $this->effectiveLimits(),
            'limitOverrides' => Wire::object(array_filter($this->limitOverrides, static fn ($v) => $v !== null)),
            'access' => $this->effectiveAccess(),
            'accessOverrides' => Wire::object($this->getAccessOverrides()),
            'usage' => $usage,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
