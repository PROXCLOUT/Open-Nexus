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

    /** Billing profile fields (all optional) with their maximum length; the wire names are the same as the property names */
    public const PROFILE = ['companyName' => 160, 'addressLine1' => 160, 'addressLine2' => 160, 'postalCode' => 20, 'city' => 100, 'region' => 100, 'country' => 2, 'vatId' => 32, 'billingEmail' => 255];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    /** active, suspended */
    #[ORM\Column(length: 20)]
    private string $status = 'active';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Legal name for invoices when it differs from the display name (companies only) */
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $companyName = null;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $addressLine1 = null;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $addressLine2 = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $postalCode = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $city = null;

    /** State, province or county */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $region = null;

    /** ISO 3166-1 alpha-2, upper case */
    #[ORM\Column(length: 2, nullable: true)]
    private ?string $country = null;

    /** Normalized (upper case, no spaces, dots or hyphens), see App\Customer\TaxProfile */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $vatId = null;

    /** Invoice recipient when it differs from the contact e-mail */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $billingEmail = null;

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

    public function getKind(): string
    {
        return $this->kind;
    }

    /** @return array<string, string|null> the billing profile, keyed by wire name */
    public function profile(): array
    {
        $out = [];
        foreach (array_keys(self::PROFILE) as $field) {
            $out[$field] = $this->{$field};
        }

        return $out;
    }

    /**
     * Sets exactly the given profile fields (`null` clears one); other fields stay. Values are already validated and normalized.
     *
     * @param array<string, string|null> $changes keys of {@see self::PROFILE}
     */
    public function setProfile(array $changes): void
    {
        foreach (array_intersect_key($changes, self::PROFILE) as $field => $value) {
            $this->{$field} = $value;
        }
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
            ...$this->profile(),
            'status' => $this->status,
            'notes' => $operator ? $this->notes : null,
            'defaultPlanId' => null, // preselection of new subscriptions, comes with the settings area
            'summary' => $summary,
            'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
