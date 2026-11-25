<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entry of the Store written by an operator (trust level `local`, ADR-0018). The content lives in versions (StoreItemVersion):
 * `headVersion` is the working copy, `publishedVersion` what customers install. Text fields (name, description, icon, category,
 * visibility) are not versioned.
 */
#[ORM\Entity]
#[ORM\Table(name: 'store_items')]
class StoreItem
{
    public const STATUSES = ['draft', 'published', 'disabled'];
    public const VISIBILITY = ['all', 'plans', 'operators'];
    public const KINDS = ['extension', 'template'];

    #[ORM\Id, ORM\Column(length: 100)]
    private string $id;

    #[ORM\Column(length: 20)]
    private string $status = 'draft';

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $publishedVersion = null;

    /** @var array<string, mixed>|null price and entitlements (`StoreEntitlements`); null = free. Not versioned. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $pricing = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param array{mode: string, planIds: list<string>} $visibility */
    public function __construct(
        string $slug,
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $description,
        #[ORM\Column(length: 60, nullable: true)]
        private ?string $icon,
        #[ORM\Column(length: 20)]
        private string $category,
        #[ORM\Column(type: 'json')]
        private array $visibility,
        #[ORM\Column(length: 40)]
        private string $headVersion,
        #[ORM\Column(length: 255)]
        private string $createdBy,
        #[ORM\Column(length: 20)]
        private string $kind = 'extension',
    ) {
        $this->id = 'local.'.$slug;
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

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    /** @return array{mode: string, planIds: list<string>} */
    public function getVisibility(): array
    {
        return $this->visibility;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getHeadVersion(): string
    {
        return $this->headVersion;
    }

    public function getPublishedVersion(): ?string
    {
        return $this->publishedVersion;
    }

    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @param array{mode: string, planIds: list<string>}|null $visibility */
    public function describe(?string $name, bool $hasDescription, ?string $description, bool $hasIcon, ?string $icon, ?string $category, ?array $visibility, ?string $kind = null): void
    {
        $this->name = $name ?? $this->name;
        $hasDescription && $this->description = $description;
        $hasIcon && $this->icon = $icon;
        $this->category = $category ?? $this->category;
        $this->visibility = $visibility ?? $this->visibility;
        $kind !== null && $this->kind = $kind;
        $this->touch();
    }

    /** @return array<string, mixed>|null */
    public function getPricing(): ?array
    {
        return $this->pricing;
    }

    /** @param array<string, mixed>|null $pricing */
    public function setPricing(?array $pricing): void
    {
        $this->pricing = $pricing;
        $this->touch();
    }

    public function setHeadVersion(string $version): void
    {
        $this->headVersion = $version;
        $this->touch();
    }

    public function publish(string $version): void
    {
        $this->status = 'published';
        $this->publishedVersion = $version;
        $this->touch();
    }

    public function disable(): void
    {
        $this->status = 'disabled';
        $this->touch();
    }

    public function enable(): void
    {
        $this->status = 'published';
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
