<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Grants;
use App\Security\Role;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 255, unique: true)]
    private string $email;

    /** Empty until an invited user accepts the invitation: such an account cannot log in */
    #[ORM\Column(length: 255)]
    private string $passwordHash = '';

    /** @var Collection<int, Membership> */
    #[ORM\OneToMany(targetEntity: Membership::class, mappedBy: 'user', cascade: ['persist', 'remove'])]
    private Collection $memberships;

    /** @var array<string, mixed>|null see App\Notification\NotificationSettings */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $notificationSettings = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    private ?Grants $grants = null;

    public function __construct(
        string $email,
        #[ORM\Column(length: 255)]
        private string $name,
        #[ORM\Column(length: 5)]
        private string $locale = 'de',
    ) {
        $this->id = Wire::id();
        $this->email = mb_strtolower(trim($email));
        $this->memberships = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return array<string, mixed>|null */
    public function getNotificationSettings(): ?array
    {
        return $this->notificationSettings;
    }

    /** @param array<string, mixed> $settings */
    public function setNotificationSettings(array $settings): void
    {
        $this->notificationSettings = $settings;
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function hasPassword(): bool
    {
        return $this->passwordHash !== '';
    }

    public function setPasswordHash(string $hash): void
    {
        $this->passwordHash = $hash;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    /** @return Collection<int, Membership> */
    public function getMemberships(): Collection
    {
        return $this->memberships;
    }

    public function addMembership(Membership $membership): void
    {
        $this->memberships->add($membership);
        $this->grants = null;
    }

    /** What the user may do; only active memberships count (an invitation grants nothing until accepted). */
    public function grants(): Grants
    {
        if ($this->grants === null) {
            $operator = false;
            $operatorCaps = null;
            $customers = $subscriptions = [];
            foreach ($this->memberships as $m) {
                if (!$m->isActive()) {
                    continue;
                }
                match (true) {
                    $m->getRole() === Role::Operator => [$operator, $operatorCaps] = [true, \App\Security\OperatorRoles::capabilitiesOf($m->getOperatorRole(), $m->getCustomRole())],
                    $m->getSubscription() !== null => $subscriptions[$m->getSubscription()->getId()] = $m->getRole(),
                    $m->getCustomer() !== null => $customers[$m->getCustomer()->getId()] = $m->getRole(),
                    default => null,
                };
            }
            $this->grants = new Grants($operator, $customers, $subscriptions, operatorCaps: $operatorCaps);
        }

        return $this->grants;
    }

    /** The request authenticates with a personal API token (restricted) or as an impersonated session: replaces the grants for this request; null = the roles of the memberships */
    public function overrideGrants(?Grants $grants): void
    {
        $this->grants = $grants;
    }

    public function isOperator(): bool
    {
        return $this->grants()->operator;
    }

    /** An operator whose role (ADR-0021) and token hold exactly this capability; customers never do. Use it instead of `isOperator()` wherever the decision is about what an operator may do. */
    public function operatorCan(string $capability): bool
    {
        return $this->isOperator() && $this->grants()->has($capability);
    }

    public function eraseCredentials(): void
    {
    }
}
