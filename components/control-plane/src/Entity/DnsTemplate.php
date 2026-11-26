<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A set of DNS record rules that zones are assigned to (ADR-0025 §4). Versioned: every change of the rules creates a {@see DnsTemplateVersion};
 * zones follow the current version unless the assignment pins one. Visible to all (`global`), to one customer or to the subscriptions of one service plan.
 */
#[ORM\Entity]
#[ORM\Table(name: 'dns_templates')]
class DnsTemplate
{
    public const KINDS = ['standard', 'wordpress', 'mail', 'static', 'tunnel', 'custom'];
    public const SCOPES = ['global', 'customer', 'plan'];

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private int $version = 1;

    #[ORM\Column]
    private bool $archived = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param list<array<string, mixed>> $records the normalized rules of the current version */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 12)]
        private string $kind,
        #[ORM\Column(length: 10)]
        private string $scope,
        #[ORM\Column(type: 'json')]
        private array $records,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $description = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $customerId = null,
        #[ORM\Column(length: 26, nullable: true)]
        private ?string $planId = null,
        #[ORM\Column]
        private bool $isDefault = false,
        #[ORM\Column]
        private bool $builtin = false,
    ) {
        $this->id = Wire::id();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getPlanId(): ?string
    {
        return $this->planId;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** @return list<array<string, mixed>> */
    public function getRecords(): array
    {
        return $this->records;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isBuiltin(): bool
    {
        return $this->builtin;
    }

    public function isArchived(): bool
    {
        return $this->archived;
    }

    public function archive(): void
    {
        [$this->archived, $this->isDefault, $this->updatedAt] = [true, false, new \DateTimeImmutable()];
    }

    public function setDefault(bool $default): void
    {
        $this->isDefault = $default;
    }

    public function rename(string $name, ?string $description): void
    {
        [$this->name, $this->description, $this->updatedAt] = [$name, $description, new \DateTimeImmutable()];
    }

    /** New rules = new version */
    public function revise(array $records): void
    {
        [$this->records, $this->updatedAt] = [$records, new \DateTimeImmutable()];
        ++$this->version;
    }

    /** @return array<string, mixed> */
    public function toArray(int $zoneCount = 0): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'description' => $this->description, 'kind' => $this->kind, 'scope' => $this->scope,
            'customerId' => $this->customerId, 'planId' => $this->planId, 'version' => $this->version, 'isDefault' => $this->isDefault, 'isBuiltin' => $this->builtin,
            'archived' => $this->archived, 'records' => $this->records, 'zoneCount' => $zoneCount, 'createdAt' => Wire::iso($this->createdAt), 'updatedAt' => Wire::iso($this->updatedAt),
        ];
    }
}
