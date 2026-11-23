<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Deployment;
use App\Entity\Job;
use App\Entity\Snapshot;
use App\Job\JobFailure;
use App\Nexusd\NexusdClientInterface;
use App\Project\SnapshotTaker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Returns the site to the state of the given deployment: restores the snapshot taken right before the next one (code and data). */
#[AsTaggedItem(index: 'site.rollback')]
final class RollbackSite extends AbstractAction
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
        $target = $this->em->find(Deployment::class, $job->getPayload()['deploymentId']) ?? throw new JobFailure('deployment.not_found');
        $site = $target->getSite();
        $later = $site->deploymentsAfter($target);
        $next = current(array_filter($later, static fn (Deployment $d) => $d->getSnapshotId() !== null)) ?: throw new JobFailure('deployment.no_snapshot');
        $snapshot = $this->em->find(Snapshot::class, (string) $next->getSnapshotId()) ?? throw new JobFailure('snapshot.not_found');

        $this->snapshots->take($project, 'pre-restore: '.$site->getName(), 'pre-restore', $job);
        $this->nexusd->call('snapshot.restore', ['cell' => $project->getSlug(), 'id' => $snapshot->getNexusdId()], self::requestId($job, 'snapshot.restore'));

        foreach ($later as $deployment) {
            if ($deployment->getStatus() === 'succeeded') {
                $deployment->finish('rolled_back');
            }
        }
        $site->setCurrentDeploymentId($target->getId());
        $site->setStatus('online');
        $this->em->flush();
    }
}
