<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\AuditEntry;
use Doctrine\ORM\EntityManagerInterface;

/** Appends to the audit log; the caller flushes. */
final readonly class Audit
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @param array<string, mixed> $params */
    public function record(string $actor, string $action, string $target, array $params = []): void
    {
        $this->em->persist(new AuditEntry($actor, $action, $target, $params));
    }
}
