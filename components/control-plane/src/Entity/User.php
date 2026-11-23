<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Capabilities;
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

    #[ORM\Column(length: 255)]
    private string $passwordHash = '';

    /** @var Collection<int, Membership> */
    #[ORM\OneToMany(targetEntity: Membership::class, mappedBy: 'user', cascade: ['persist', 'remove'])]
    private Collection $memberships;

    /** @var array<string, mixed>|null see App\Notification\NotificationSettings */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $notificationSettings = null;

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
    }

    public function roleIn(?Project $project): ?Role
    {
        foreach ($this->memberships as $membership) {
            if ($membership->getProject()?->getId() === $project?->getId()) {
                return $membership->getRole();
            }
        }

        return null;
    }

    public function isGranted(string $capability, ?Project $project = null): bool
    {
        return in_array($capability, ($role = $this->roleIn($project)) ? Capabilities::forRole($role) : [], true);
    }

    /** @return list<Project> */
    public function projects(): array
    {
        $projects = [];
        foreach ($this->memberships as $membership) {
            if ($project = $membership->getProject()) {
                $projects[] = $project;
            }
        }

        return $projects;
    }

    public function eraseCredentials(): void
    {
    }
}
