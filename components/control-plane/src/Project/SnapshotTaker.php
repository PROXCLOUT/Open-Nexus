<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Snapshot;
use App\Nexusd\NexusdClientInterface;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SnapshotTaker
{
    public function __construct(private EntityManagerInterface $em, private NexusdClientInterface $nexusd)
    {
    }

    /** Idempotent per job and kind: a retried job reuses the snapshot it already took. */
    public function take(Project $project, string $label, string $kind, Job $job): Snapshot
    {
        $existing = $this->em->getRepository(Snapshot::class)->findOneBy(['jobId' => $job->getId(), 'kind' => $kind]);
        if ($existing !== null) {
            return $existing;
        }

        $result = $this->nexusd->call('snapshot.create', ['cell' => $project->getSlug(), 'label' => $label], $job->getId().':snapshot.'.$kind);
        $snapshot = new Snapshot($project, $result['id'], $label, $kind, (int) ($result['sizeBytes'] ?? 0), $job->getId());
        $this->em->persist($snapshot);
        $this->em->flush();

        return $snapshot;
    }
}
