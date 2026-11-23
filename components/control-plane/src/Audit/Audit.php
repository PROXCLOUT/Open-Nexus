<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\AuditEntry;
use App\Entity\Customer;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;

/** Appends to the audit log; the caller flushes. */
final readonly class Audit
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @param array<string, mixed> $params */
    public function record(string $actor, string $action, string $target, array $params = [], Subscription|Customer|null $scope = null): void
    {
        $this->recordIds($actor, $action, $target, $params, $scope?->customerId(), $scope?->subscriptionId());
    }

    /** @param array<string, mixed> $params */
    public function recordIds(string $actor, string $action, string $target, array $params = [], ?string $customerId = null, ?string $subscriptionId = null): void
    {
        $this->em->persist(new AuditEntry($actor, $action, $target, $params, $customerId, $subscriptionId));
    }
}
