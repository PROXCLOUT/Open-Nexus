<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\BackupRun;
use App\Entity\BackupTarget;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\Label;
use App\Nexusd\NexusdException;
use App\Project\CellLifecycle;
use App\Project\EnvironmentJobs;
use Doctrine\ORM\EntityManagerInterface;

/** Backup job types: create, restore, delete and the restore test (restore into a temporary cell, check, discard). */
final readonly class BackupJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private BackupTaker $taker,
        private Cells $cells,
        private Events $events,
        private BackupTargets $targets,
        private EnvironmentJobs $environments,
        private CellLifecycle $lifecycle,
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
        // a restore into a new environment that failed leaves no half-built "provisioning" environment behind (found on the real host:
        // it could not be deleted and used up the environment limit): it becomes `error` like a failed environment.create
        $new = $job->getType() === 'backup.restore' ? $this->em->find(Environment::class, $job->getPayload()['newEnvironmentId'] ?? '') : null;
        if ($new !== null && !$new->isActive()) {
            $new->setStatus('error');
            $this->em->flush();
        }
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

    /**
     * Local snapshot (`snapshot.restore`) or, with `sourceTargetId`, a restic restore from the target: in place, only files, only databases or
     * into a new environment. nexusd snapshots the current state first (`preRestoreSnapshotId`); it is recorded as a `pre-restore` backup.
     */
    private function restore(Backup $backup, Job $job): void
    {
        $backup->isReady() || throw new JobFailure('backup.not_ready');
        $p = $job->getPayload();
        $mode = (string) ($p['mode'] ?? 'in_place');
        $source = isset($p['sourceTargetId']) ? $this->em->find(BackupTarget::class, $p['sourceTargetId']) : null;
        if ($mode === 'new_environment') {
            $this->restoreIntoNew($backup, $job, $source);

            return;
        }
        if ($source === null) {
            $result = $this->cells->call($backup->getEnvironment(), 'snapshot.restore', ['id' => $backup->getNexusdId()], $job->step('snapshot.restore'));
            isset($result['preRestoreSnapshotId']) && $this->taker->adopt($backup->getEnvironment(), 'pre-restore: '.$backup->getLabel(), 'pre-restore', $result['preRestoreSnapshotId']);

            return;
        }
        $environment = $backup->getEnvironment();
        $to = ['cell' => $environment->cellId(), 'mode' => $mode, 'overwrite' => (bool) ($p['overwrite'] ?? false)];
        $mode === 'files' && $to['paths'] = array_values($p['paths'] ?? []);
        if ($mode === 'databases') {
            $to['services'] = array_values(array_map(fn (string $id) => ($this->em->find(Service::class, $id) ?? throw new JobFailure('service.not_found'))->getWorkload(), $p['serviceIds'] ?? []));
        }
        $result = $this->targets->call($source, 'backup.restic.restore', ['resticSnapshotId' => $this->resticSnapshot($backup, $source), 'to' => $to], 'read', $job->step('restic.restore'), $this->cells->client($environment));
        isset($result['preRestoreSnapshotId']) && $this->taker->adopt($environment, 'pre-restore: '.$backup->getLabel(), 'pre-restore', $result['preRestoreSnapshotId']);
    }

    private function resticSnapshot(Backup $backup, BackupTarget $target): string
    {
        $run = $this->em->getRepository(BackupRun::class)->findOneBy(['backup' => $backup, 'target' => $target, 'status' => 'succeeded'], ['startedAt' => 'DESC']) ?? throw new JobFailure('backup.source_not_available');

        return (string) $run->getResticSnapshotId();
    }

    /** The live environment stays untouched: the backup becomes a new staging environment (cell from the snapshot or an empty cell filled from the target). */
    private function restoreIntoNew(Backup $backup, Job $job, ?BackupTarget $source): void
    {
        $new = $this->em->find(Environment::class, $job->getPayload()['newEnvironmentId'] ?? '') ?? throw new JobFailure('environment.not_found');
        if ($new->isActive()) {
            return; // a repeated run
        }
        $origin = $backup->getEnvironment();
        $label = Label::of($new->getProject()->getName(), $new->getName());
        if ($source === null) {
            $this->cells->cell($new, 'cell.clone', ['label' => $label, 'from' => ['cell' => $origin->cellId(), 'snapshotId' => $backup->getNexusdId()], 'limits' => $new->cellLimits(), 'copyData' => true], $job->step('cell.clone'), true);
        } else {
            $this->cells->cell($new, 'cell.create', ['label' => $label, 'isolation' => $new->getProject()->getIsolation()->value, 'limits' => $new->cellLimits()], $job->step('cell.create'), true);
            $this->targets->call($source, 'backup.restic.restore', ['resticSnapshotId' => $this->resticSnapshot($backup, $source), 'to' => ['cell' => $new->cellId(), 'mode' => 'new_cell', 'overwrite' => false]], 'read', $job->step('restic.restore'), $this->cells->client($new));
        }
        $this->environments->cloneServices($origin, $new, $job);
        $new->setStatus('active');
        $this->em->flush();
        $this->lifecycle->applyEgress($new, $job->step('cell.egress.set'));
        $this->events->publish(
            'environment.created',
            ['project' => $new->getProject()->getName(), 'environment' => $new->getName(), 'kind' => $new->getKind()],
            ['customerId' => $new->customerId(), 'subscriptionId' => (string) $new->subscriptionId(), 'projectId' => $new->projectId(), 'environmentId' => $new->getId()],
        );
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
