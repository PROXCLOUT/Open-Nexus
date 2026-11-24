<?php

declare(strict_types=1);

namespace App\Software;

use App\Security\InProject;

/** The scope ids of something that is not loaded as an entity (inventory rows, findings): enough for `Grants::has` and `Grants::canSee`. */
final readonly class ScopeRef implements InProject
{
    public function __construct(private string $customerId, private ?string $subscriptionId, private string $projectId)
    {
    }

    /** @param array<string, mixed> $row an `InstalledSoftware` row */
    public static function of(array $row): self
    {
        return new self((string) $row['customerId'], $row['subscriptionId'], (string) $row['projectId']);
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function projectId(): string
    {
        return $this->projectId;
    }
}
