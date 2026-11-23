<?php

declare(strict_types=1);

namespace App\Service;

use App\Backup\BackupTaker;
use App\Entity\Backup;
use App\Entity\Deployment;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

/** `service.deploy` and `service.rollback`. */
final readonly class DeployJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private DeployRunner $runner, private BackupTaker $backups, private Cells $cells)
    {
    }

    public static function types(): array
    {
        return ['service.deploy', 'service.rollback'];
    }

    public function run(Job $job): ?array
    {
        $deployment = $this->em->find(Deployment::class, $job->getPayload()['deploymentId']) ?? throw new JobFailure('deployment.not_found');
        $job->getType() === 'service.deploy' ? $this->runner->deploy($deployment, $job) : $this->rollback($deployment, $job);

        return null;
    }

    public function failed(Job $job): void
    {
        $deployment = $this->em->find(Deployment::class, $job->getPayload()['deploymentId']);
        if ($deployment !== null && $job->getType() === 'service.deploy') {
            $this->runner->fail($deployment, $job->getErrorCode());
        }
    }

    /**
     * Returns the subscription to the state the target deployment left behind: restores the backup taken right before
     * the next deployment (code and data of the whole cell, the plan says so). Later deployments become `rolled_back`.
     */
    private function rollback(Deployment $target, Job $job): void
    {
        $service = $target->getService();
        $subscription = $service->getSubscription();
        $later = array_values(array_filter(
            $this->em->getRepository(Deployment::class)->findBy(['service' => $service], ['createdAt' => 'ASC', 'id' => 'ASC']),
            static fn (Deployment $d) => strcmp($d->getId(), $target->getId()) > 0,
        ));
        $next = current(array_filter($later, static fn (Deployment $d) => $d->getBackupId() !== null)) ?: throw new JobFailure('deployment.no_snapshot');
        $backup = $this->em->find(Backup::class, (string) $next->getBackupId()) ?? throw new JobFailure('backup.not_found');

        $this->backups->take($subscription, 'pre-restore: '.$service->getName(), 'pre-restore', $job, 'backup');
        $this->cells->call($subscription, 'snapshot.restore', ['id' => $backup->getNexusdId()], $job->step('snapshot.restore'));

        foreach ($later as $deployment) {
            $deployment->getStatus() === 'succeeded' && $deployment->finish('rolled_back');
        }
        $service->setCurrentDeploymentId($target->getId());
        $service->setStatus('online');
        $this->em->flush();
    }
}
