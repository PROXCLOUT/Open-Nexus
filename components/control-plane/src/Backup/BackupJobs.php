<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\Job;
use App\Entity\Service;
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
        $backup->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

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
            $backup->recordRestoreTest(false, $backup->getRestoreTestChecks());
            $this->em->flush();
            $this->events->publish('backup.restore_test_failed', $this->params($backup) + ['code' => $job->getErrorCode() ?? 'internal.error'], BackupTaker::ids($backup), 'backup.restore_test_failed:'.$job->getId());
        }
    }

    private function create(Backup $backup, Job $job): void
    {
        $this->taker->run($backup, $job, 'snapshot');
        $this->events->publish('backup.created', $this->params($backup) + ['kind' => $backup->getKind()], BackupTaker::ids($backup), 'backup.created:'.$backup->getId());
    }

    /** nexusd snapshots the current state first (`preRestoreSnapshotId`); it is recorded as a `pre-restore` backup. */
    private function restore(Backup $backup, Job $job): void
    {
        $backup->isReady() || throw new JobFailure('backup.not_ready');
        $result = $this->cells->call($backup->getEnvironment(), 'snapshot.restore', ['id' => $backup->getNexusdId()], $job->step('snapshot.restore'));
        isset($result['preRestoreSnapshotId']) && $this->taker->adopt($backup->getEnvironment(), 'pre-restore: '.$backup->getLabel(), 'pre-restore', $result['preRestoreSnapshotId']);
    }

    /** Deleting needs the second signature (`snapshot.delete`, N5): the assertion travels in the payload, nexusd verifies it. */
    private function delete(Backup $backup, Job $job): void
    {
        if ($backup->getNexusdId() !== null) {
            try {
                $this->cells->call($backup->getEnvironment(), 'snapshot.delete', ['id' => $backup->getNexusdId()], $job->step('snapshot.delete'), $job->getPayload()['approval'] ?? null);
            } catch (NexusdException $e) {
                $e->httpStatus === 404 || throw $e; // 404: gone already
            }
        }
        $this->em->remove($backup);
        $this->em->flush();
    }

    /**
     * Export the snapshot, import it into a temporary cell (named after the backup), check that it comes up and that its
     * databases start and answer (N6), discard the copy.
     */
    private function restoreTest(Backup $backup, Job $job): void
    {
        $environment = $backup->getEnvironment();
        $backup->isReady() || throw new JobFailure('backup.not_ready');
        $node = $this->cells->node($environment);
        $client = $this->cells->client($environment);
        $temporary = 'c-'.strtolower($backup->getId());

        $checks = [];
        try {
            $export = $this->cells->cell($environment, 'cell.export', ['snapshotId' => $backup->getNexusdId()], $job->step('export'));
            $client->call('cell.import', [
                'name' => $temporary,
                'isolation' => $environment->getProject()->getIsolation()->value,
                'limits' => $environment->cellLimits(),
                'from' => ['address' => $node->exportAddress(), 'exportId' => $export['exportId'], 'transferToken' => $export['transferToken'], 'sha256' => $export['sha256']],
            ], $job->step('import'));
            $checks[] = ['id' => 'cell.imported', 'ok' => array_filter($client->call('cell.list')['cells'] ?? [], static fn (array $c) => $c['name'] === $temporary) !== []];
            foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment, 'kind' => 'database']) as $database) {
                $status = $client->call('workload.status', ['cell' => $temporary, 'service' => $database->getWorkload()]);
                $checks[] = ['id' => 'database.starts', 'ok' => ($status['state'] ?? '') === 'running', 'detail' => $database->getName()];
                $checks[] = ['id' => 'database.answers', 'ok' => ($status['health'] ?? '') === 'healthy', 'detail' => $database->getName()];
            }
        } catch (NexusdException $e) {
            throw $e->isRetryable() ? $e : new JobFailure('backup.restore_test_failed', ['code' => $e->errorCode]);
        } finally {
            try {
                $client->call('cell.delete', ['name' => $temporary], $job->step('cleanup'));
            } catch (NexusdException) {
                // nothing to clean up, or nexusd is gone: the reconciler reports stray cells
            }
        }

        $passed = array_filter($checks, static fn (array $c) => !$c['ok']) === [];
        $backup->recordRestoreTest($passed, $checks);
        $this->em->flush();
        $passed || throw new JobFailure('backup.restore_test_failed');
        $this->events->publish('backup.restore_tested', $this->params($backup), BackupTaker::ids($backup), 'backup.restore_tested:'.$job->getId());
    }

    /** @return array<string, string> */
    private function params(Backup $backup): array
    {
        return ['subscription' => $backup->getSubscription()->getName(), 'label' => $backup->getLabel()];
    }
}
