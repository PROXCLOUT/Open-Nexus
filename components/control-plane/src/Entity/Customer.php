<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'customers')]
class Customer implements Scoped
{
    public const KINDS = ['company', 'person'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** active, suspended */
    #[ORM\Column(length: 20)]
    private string $status = 'active';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 120)]
        private string $name,
        /** company, person */
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(length: 255)]
        private string $contactEmail,
        #[ORM\Column(length: 5)]
        private string $locale = 'de',
        /** Operator-only */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $notes = null,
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
        return $this->id;
    }

    public function subscriptionId(): ?string
    {
        return null;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getContactEmail(): string
    {
        return $this->contactEmail;
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function setSuspended(bool $suspended): void
    {
        $this->status = $suspended ? 'suspended' : 'active';
    }

    /** @param array{name?: string, kind?: string, contactEmail?: string, locale?: string} $changes */
    public function update(array $changes): void
    {
        $this->name = $changes['name'] ?? $this->name;
        $this->kind = $changes['kind'] ?? $this->kind;
        $this->contactEmail = $changes['contactEmail'] ?? $this->contactEmail;
        $this->locale = $changes['locale'] ?? $this->locale;
    }

    public function setNotes(?string $notes): void
    {
        $this->notes = $notes;
    }

    /**
     * @param array{subscriptions: int, services: int, domains: int, users: int} $summary
     * @param list<string>                                                      $permissions
     */
    public function toArray(array $summary, array $permissions, bool $operator): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'contactEmail' => $this->contactEmail,
            'locale' => $this->locale,
            'status' => $this->status,
            'notes' => $operator ? $this->notes : null,
            'defaultPlanId' => null, // preselection of new subscriptions, comes with the settings area
            'summary' => $summary,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
