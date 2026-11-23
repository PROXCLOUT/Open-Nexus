<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\Service;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** What a restore or rollback loses (N2): nexusd's `snapshot.diff`, turned into the `PlanImpact` of the plan. */
final readonly class RestoreImpact
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells)
    {
    }

    /** @return array<string, mixed>|null null when nexusd cannot say (the plan then carries no impact) */
    public function of(Backup $backup): ?array
    {
        if ($backup->getNexusdId() === null) {
            return null;
        }
        try {
            $diff = $this->cells->call($backup->getEnvironment(), 'snapshot.diff', ['id' => $backup->getNexusdId()]);
        } catch (NexusdException) {
            return null;
        }
        $byWorkload = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $backup->getEnvironment(), 'kind' => 'database']) as $database) {
            $byWorkload[$database->getWorkload()] = $database;
        }
        $databases = [];
        foreach ($diff['databases'] ?? [] as $row) {
            $database = $byWorkload[$row['service']] ?? null;
            $database === null || $databases[] = ['serviceId' => $database->getId(), 'engine' => $database->getSpec()['engine'], 'newRows' => $row['newRows'] ?? null];
        }
        $rows = array_filter(array_column($databases, 'newRows'), static fn ($n) => $n !== null);

        return [
            'since' => $diff['since'] ?? null,
            'changedFiles' => $diff['changedFiles'] ?? null,
            'newFiles' => $diff['newFiles'] ?? null,
            'removedFiles' => $diff['removedFiles'] ?? null,
            'newDatabaseRows' => $rows === [] ? null : array_sum($rows),
            'databases' => $databases,
            'preRestoreBackup' => true,
        ];
    }

    /** The `plan.impact` step for the plan, when there is an impact @return list<array{string, array<string, int|null>}> */
    public static function steps(?array $impact): array
    {
        return $impact === null ? [] : [['plan.impact', [
            'changedFiles' => $impact['changedFiles'], 'newFiles' => $impact['newFiles'], 'removedFiles' => $impact['removedFiles'], 'newDatabaseRows' => $impact['newDatabaseRows'],
        ]]];
    }
}
