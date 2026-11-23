<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\Job;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Backup job types: create, restore, delete and the restore test (restore into a temporary cell, check, discard). */
final readonly class BackupJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private BackupTaker $taker,
        private Cells $cells,
        private Events $events,
    ) {
    }

    public static function types(): array
    {
        return ['backup.create', 'backup.restore', 'backup.delete', 'backup.restore_test'];
    }

    public function run(Job $job): ?array
    {
        $backup = $this->em->find(Backup::class, $job->getPayload()['backupId']) ?? throw new JobFailure('backup.not_found');
        $backup->getSubscription()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        match ($job->getType()) {
            'backup.create' => $this->create($backup, $job),
            'backup.restore' => $this->restore($backup, $job),
            'backup.delete' => $this->delete($backup, $job),
            default => $this->restoreTest($backup, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        $backup = $this->em->find(Backup::class, $job->getPayload()['backupId'] ?? '');
        if ($backup !== null && $job->getType() === 'backup.restore_test') {
            $backup->recordRestoreTest(false);
            $this->em->flush();
            $this->events->publish('backup.restore_test_failed', $this->params($backup) + ['code' => $job->getErrorCode() ?? 'internal.error'], $this->ids($backup), 'backup.restore_test_failed:'.$job->getId());
        }
    }

    private function create(Backup $backup, Job $job): void
    {
        $this->taker->run($backup, $job, 'snapshot');
        $this->events->publish('backup.created', $this->params($backup) + ['kind' => $backup->getKind()], $this->ids($backup), 'backup.created:'.$backup->getId());
    }

    private function restore(Backup $backup, Job $job): void
    {
        $backup->isReady() || throw new JobFailure('backup.not_ready');
        $this->taker->take($backup->getSubscription(), 'pre-restore: '.$backup->getLabel(), 'pre-restore', $job, 'backup');
        $this->cells->call($backup->getSubscription(), 'snapshot.restore', ['id' => $backup->getNexusdId()], $job->step('snapshot.restore'));
    }

    private function delete(Backup $backup, Job $job): void
    {
        $backup->getNexusdId() === null || $this->cells->idempotent($backup->getSubscription(), 'snapshot.delete', ['id' => $backup->getNexusdId()], $job->step('snapshot.delete'));
        $this->em->remove($backup);
        $this->em->flush();
    }

    /** Export the snapshot, import it as `<slug>-rt` on the same node, check that the copy runs, delete the copy. */
    private function restoreTest(Backup $backup, Job $job): void
    {
        $subscription = $backup->getSubscription();
        $backup->isReady() || throw new JobFailure('backup.not_ready');
        $node = $this->cells->node($subscription);
        $client = $this->cells->client($subscription);
        $temporary = substr($this->cells->name($subscription), 0, 38).'-rt';
        $limits = $subscription->effectiveLimits();

        try {
            $export = $this->cells->cell($subscription, 'cell.export', ['snapshotId' => $backup->getNexusdId()], $job->step('export'));
            $client->call('cell.import', [
                'name' => $temporary,
                'isolation' => $subscription->getIsolation()->value,
                'limits' => ['cpu' => $limits['cpu'], 'memoryMB' => $limits['memoryMB'], 'diskGB' => $limits['diskGB']],
                'from' => ['address' => $node->exportAddress(), 'exportId' => $export['exportId'], 'transferToken' => $export['transferToken'], 'sha256' => $export['sha256']],
            ], $job->step('import'));
            $restored = array_filter($client->call('cell.list')['cells'] ?? [], static fn (array $c) => $c['name'] === $temporary);
            $restored !== [] || throw new JobFailure('backup.restore_test_failed');
        } catch (NexusdException $e) {
            throw $e->isRetryable() ? $e : new JobFailure('backup.restore_test_failed', ['code' => $e->errorCode]);
        } finally {
            try {
                $client->call('cell.delete', ['name' => $temporary], $job->step('cleanup'));
            } catch (NexusdException) {
                // nothing to clean up, or nexusd is gone: the reconciler reports stray cells
            }
        }

        $backup->recordRestoreTest(true);
        $this->em->flush();
        $this->events->publish('backup.restore_tested', $this->params($backup), $this->ids($backup), 'backup.restore_tested:'.$job->getId());
    }

    /** @return array<string, string> */
    private function params(Backup $backup): array
    {
        return ['subscription' => $backup->getSubscription()->getName(), 'label' => $backup->getLabel()];
    }

    /** @return array<string, string> */
    private function ids(Backup $backup): array
    {
        return ['customerId' => $backup->customerId(), 'subscriptionId' => $backup->getSubscription()->getId(), 'backupId' => $backup->getId()];
    }
}
