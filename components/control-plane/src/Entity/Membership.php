<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Role;
use Doctrine\ORM\Mapping as ORM;

/**
 * A role of a user: platform (no customer, no subscription), on a customer, or on one subscription.
 * Invited members hold the role as `invited` until they accept; it grants nothing before.
 */
#[ORM\Entity]
#[ORM\Table(name: 'memberships')]
class Membership
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 10)]
    private string $status = 'active';

    /** Platform role only (ADR-0021): `administrator|support|technician|readonly|custom` (then `customRole`) */
    #[ORM\Column(length: 20, options: ['default' => 'administrator'])]
    private string $operatorRole = 'administrator';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?OperatorRole $customRole = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'memberships')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(enumType: Role::class, length: 20)]
        private Role $role,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Customer $customer = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Subscription $subscription = null,
        bool $invited = false,
    ) {
        $this->id = Wire::id();
        $this->status = $invited ? 'invited' : 'active';
        $this->createdAt = new \DateTimeImmutable();
        $user->addMembership($this);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function setRole(Role $role): void
    {
        $this->role = $role;
    }

    public function getOperatorRole(): string
    {
        return $this->operatorRole;
    }

    public function getCustomRole(): ?OperatorRole
    {
        return $this->customRole;
    }

    /** @param string $key a built-in key of `OperatorRoles::BUILTIN` or `custom` together with the role */
    public function setOperatorRole(string $key, ?OperatorRole $custom = null): void
    {
        $this->operatorRole = $custom === null ? $key : 'custom';
        $this->customRole = $custom;
        $this->user->overrideGrants(null);
    }

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function getSubscription(): ?Subscription
    {
        return $this->subscription;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function activate(): void
    {
        $this->status = 'active';
    }

    /** Switched off by the customer (or an operator): grants nothing, but the user and the role stay */
    public function disable(): void
    {
        $this->status = 'disabled';
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
