<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;

/** What "Endgültig löschen" of projects or a subscription destroys, as plan steps (counted, so the operator reads exactly what goes) and the cells that need a second signature. */
final readonly class PurgeNowPlan
{
    public function __construct(private EntityManagerInterface $em, private CellLifecycle $lifecycle)
    {
    }

    /** @return list<Environment> every cell of the project that still exists (a cell being removed is skipped) */
    public function cells(Project $project): array
    {
        return $this->lifecycle->environments($project, ['provisioning', 'active', 'stopped', 'suspended', 'quarantined', 'error', 'pending_deletion']);
    }

    /**
     * @param list<Project> $projects
     *
     * @return list<string|array{0: string, 1: array<string, mixed>}>
     */
    public function steps(array $projects, string $reason, string $what, string $name): array
    {
        $cells = 0;
        $services = $domains = $backups = 0;
        foreach ($projects as $project) {
            foreach ($this->cells($project) as $environment) {
                ++$cells;
                $services += $this->count(Service::class, $environment);
                $domains += $this->count(Domain::class, $environment);
                $backups += $this->count(Backup::class, $environment);
            }
        }

        return [
            ['plan.purge_now_'.$what, ['name' => $name, 'projects' => count($projects), 'cells' => $cells, 'services' => $services, 'domains' => $domains, 'backups' => $backups]],
            ['plan.purge_now_reason', ['reason' => $reason]],
            'plan.purge_now_irreversible',
            $cells > 1 ? ['plan.purge_now_second_signature_per_cell', ['cells' => $cells]] : 'plan.purge_now_second_signature',
        ];
    }

    private function count(string $class, Environment $environment): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(x.id) FROM '.$class.' x WHERE x.environment = :e')->setParameter('e', $environment)->getSingleScalarResult();
    }
}
