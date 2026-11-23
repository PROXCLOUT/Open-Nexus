<?php

declare(strict_types=1);

namespace App\Reconcile;

use App\Entity\Project;
use App\Nexusd\NexusdClientInterface;
use App\Notification\Notifier;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** Compares desired cells (projects) with the cells nexusd really has. Reports drift, never deletes. */
final readonly class Reconciler
{
    public function __construct(
        private EntityManagerInterface $em,
        private NexusdClientInterface $nexusd,
        private Notifier $notifier,
        private Settings $settings,
    ) {
    }

    /** @return list<array<string, mixed>> CellStatus objects */
    public function scan(): array
    {
        $actual = [];
        foreach ($this->nexusd->call('cell.list')['cells'] ?? [] as $cell) {
            $actual[$cell['name']] = $cell;
        }

        $statuses = [];
        foreach ($this->em->getRepository(Project::class)->findAll() as $project) {
            $cell = $actual[$project->getSlug()] ?? null;
            unset($actual[$project->getSlug()]);
            $deleting = $project->getStatus() === 'deleting';
            $statuses[] = [
                'name' => $project->getSlug(),
                'projectId' => $project->getId(),
                'desired' => $deleting ? 'absent' : 'present',
                'actual' => $cell['state'] ?? null,
                // Provisioning and deleting projects are in flux, not drifting
                'drift' => $project->isReady() && $cell === null,
                'isolation' => $project->getIsolation()->value,
            ];
        }
        foreach ($actual as $name => $cell) { // cells nobody asked for
            $statuses[] = ['name' => $name, 'projectId' => null, 'desired' => 'absent', 'actual' => $cell['state'], 'drift' => true, 'isolation' => $cell['isolation']];
        }

        return $statuses;
    }

    /** Remembers the drifting cells; a `cell.drift` operator notification for each newly drifting one. */
    public function reconcile(): int
    {
        $drifting = array_column(array_filter($this->scan(), static fn (array $c) => $c['drift']), null, 'name');
        $known = $this->settings->getJson('reconcile.drift') ?? [];

        foreach (array_diff_key($drifting, array_flip($known)) as $name => $cell) {
            $this->notifier->notify(
                'cell.drift',
                ['name' => $name, 'desired' => $cell['desired'], 'actual' => $cell['actual']],
                'warning',
                'operator',
                $cell['projectId'],
                '/operator/cells',
            );
        }
        $this->settings->setJson('reconcile.drift', array_keys($drifting));

        return count($drifting);
    }
}
