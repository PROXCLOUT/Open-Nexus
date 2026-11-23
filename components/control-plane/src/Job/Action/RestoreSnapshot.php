<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Entity\Snapshot;
use App\Job\JobFailure;
use App\Nexusd\NexusdClientInterface;
use App\Project\SnapshotTaker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'snapshot.restore')]
final class RestoreSnapshot extends AbstractAction
{
    public function __construct(
        EntityManagerInterface $em,
        private readonly NexusdClientInterface $nexusd,
        private readonly SnapshotTaker $snapshots,
    ) {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $project = $this->readyProject($job);
        $snapshot = $this->em->find(Snapshot::class, $job->getPayload()['snapshotId']) ?? throw new JobFailure('snapshot.not_found');

        $this->snapshots->take($project, 'pre-restore: '.$snapshot->getLabel(), 'pre-restore', $job);
        $this->nexusd->call('snapshot.restore', ['cell' => $project->getSlug(), 'id' => $snapshot->getNexusdId()], self::requestId($job, 'snapshot.restore'));
    }
}
