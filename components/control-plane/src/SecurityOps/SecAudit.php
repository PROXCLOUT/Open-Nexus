<?php

declare(strict_types=1);

namespace App\SecurityOps;

use App\Audit\Audit;
use App\Entity\User;
use App\Security\InProject;

/** Audit events of the security stack (contracts/audit-events.md): the actor is the user, the category is chosen here, the scope comes from the affected resource. */
final readonly class SecAudit
{
    public function __construct(private Audit $audit)
    {
    }

    /** @param array<string, mixed> $metadata */
    public function log(User|string $actor, string $action, string $target, array $metadata = [], ?InProject $scope = null, string $category = 'configuration'): void
    {
        $this->audit->log($action, [
            'category' => $category,
            'actor' => $actor instanceof User ? ['type' => 'user', 'id' => $actor->getId()] : $actor,
            'resource' => ['type' => explode('.', $action)[0], 'id' => $target],
            'metadata' => $metadata,
            'customer_id' => $scope?->customerId(),
            'subscription_id' => $scope?->subscriptionId(),
            'project_id' => $scope?->projectId(),
        ]);
    }
}
