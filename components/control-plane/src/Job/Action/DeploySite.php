<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Deployment;
use App\Entity\Job;
use App\Job\JobFailure;
use App\Nexusd\NexusdClientInterface;
use App\Project\SnapshotTaker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'site.deploy')]
final class DeploySite extends AbstractAction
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
        $deployment = $this->deployment($job);
        $site = $deployment->getSite();
        if ($deployment->getStatus() === 'succeeded') {
            return;
        }

        $deployment->start();
        $site->setStatus('deploying');
        $this->em->flush();

        // Rollback including data: always snapshot before changing anything
        $deployment->attachSnapshot($this->snapshots->take($project, 'pre-deploy: '.$site->getName(), 'pre-deploy', $job));
        $result = $this->nexusd->call('workload.deploy', [
            'cell' => $project->getSlug(),
            'runtime' => $site->getRuntime()->value,
            'source' => $site->getGitUrl() === null ? null : ['git' => $site->getGitUrl(), 'ref' => $deployment->getRef() ?? $site->getBranch() ?? 'main'],
        ], self::requestId($job, 'workload.deploy'));

        $deployment->finish('succeeded', $result['revision'] ?? null);
        $site->setStatus('online');
        $site->setCurrentDeploymentId($deployment->getId());
        $this->em->flush();
    }

    public function failed(Job $job): void
    {
        $deployment = $this->deployment($job);
        $deployment->finish('failed');
        $deployment->getSite()->setStatus('error');
        $this->em->flush();
    }

    private function deployment(Job $job): Deployment
    {
        return $this->em->find(Deployment::class, $job->getPayload()['deploymentId']) ?? throw new JobFailure('deployment.not_found');
    }
}
