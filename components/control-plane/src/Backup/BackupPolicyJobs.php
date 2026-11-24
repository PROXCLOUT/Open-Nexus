<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\BackupPolicy;
use App\Entity\BackupRun;
use App\Entity\BackupTarget;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\RestoreTestRecord;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `backup_policy.run` (local snapshot, then restic to every target), `backup_policy.restore_test` (restore a sample into a temporary cell, check it,
 * discard it), `backup_policy.delete`, `backup_target.check` and `backup_target.delete`.
 */
final readonly class BackupPolicyJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private BackupPolicies $policies,
        private BackupTargets $targets,
        private BackupTaker $taker,
        private Cells $cells,
        private Events $events,
    ) {
    }

    public static function types(): array
    {
        return ['backup_policy.run', 'backup_policy.restore_test', 'backup_policy.delete', 'backup_target.check', 'backup_target.delete'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();

        return match ($job->getType()) {
            'backup_policy.run' => $this->runPolicy($this->policy($p), $job, (string) ($p['trigger'] ?? 'schedule')),
            'backup_policy.restore_test' => $this->restoreTest($this->policy($p), $job, (string) ($p['trigger'] ?? 'schedule')),
            'backup_policy.delete' => $this->deletePolicy($p),
            'backup_target.check' => $this->checkTarget($p),
            default => $this->deleteTarget($p),
        };
    }

    public function failed(Job $job): void
    {
    }

    /** @param array<string, mixed> $p */
    private function policy(array $p): BackupPolicy
    {
        return $this->em->find(BackupPolicy::class, $p['policyId'] ?? '') ?? throw new JobFailure('backuppolicy.not_found');
    }

    /** @return array<string, mixed> */
    private function runPolicy(BackupPolicy $policy, Job $job, string $trigger): array
    {
        $environments = $policy->getScopeType() === 'system' ? [null] : $this->policies->environments($policy);
        $targets = $this->policies->targets($policy);
        $ok = 0;
        $failed = 0;
        $lastCode = 'internal.error';
        foreach ($environments as $environment) {
            $backup = null;
            try {
                $backup = $environment === null ? null : $this->taker->take($environment, 'policy: '.$policy->getName(), 'scheduled', $job, 'snap-'.$environment->getId());
            } catch (NexusdException $e) {
                // without a local snapshot restic has nothing consistent to read: every target of this environment fails
                foreach ($targets as $target) {
                    $this->record($policy, $target, $environment, null, $trigger)->fail($e->errorCode);
                    ++$failed;
                }
                $lastCode = $e->errorCode;
                $this->em->flush();
                continue;
            }
            foreach ($targets as $target) {
                $run = $this->record($policy, $target, $environment, $backup, $trigger);
                try {
                    $result = $this->targets->call($target, 'backup.restic.backup', [
                        'cell' => $environment?->cellId() ?? 'platform',
                        'snapshotId' => $backup?->getNexusdId(),
                        'tags' => ['policy:'.$policy->getId()],
                        'excludes' => [],
                        'limits' => (object) ($target->getLimits() + ['uploadKbps' => null, 'downloadKbps' => null, 'connections' => 5]),
                        'hooks' => array_map(static fn (array $h) => $h['serviceKind'].'.'.$h['action'], $policy->getConsistencyHooks()),
                        'databases' => $policy->includesDatabases(),
                        'mail' => $policy->includesMail(),
                    ], 'write', $job->step('b-'.($environment?->getId() ?? 'sys').'-'.$target->getId()), $environment === null ? null : $this->cells->client($environment));
                    $run->succeed($result);
                    $target->recordBackupSuccess();
                    $this->refreshUsage($target, $environment);
                    ++$ok;
                } catch (NexusdException $e) {
                    if ($e->isRetryable() && $job->getAttempts() < Job::MAX_ATTEMPTS) {
                        $run->fail($e->errorCode);
                        $this->em->flush();

                        throw $e; // the job runs again (same request ids)
                    }
                    $run->fail($e->errorCode);
                    $lastCode = $e->errorCode;
                    ++$failed;
                    $this->events->publish('backup_target.unreachable', ['target' => $target->getName(), 'code' => $e->errorCode], ['backupTargetId' => $target->getId()], 'backup_target.unreachable:'.$target->getId().':'.date('Y-m-d'));
                }
                $this->em->flush();
            }
        }
        $policy->recordRun($failed === 0 && $ok + $failed > 0);
        $due = $policy->getNextRunAt();
        $due !== null && $due > new \DateTimeImmutable() || $policy->scheduleNext($this->policies->nextRun($policy->getSchedule()), $policy->getNextRestoreTestAt()); // the scheduler already moved the date
        $this->em->flush();
        if ($failed > 0) {
            $n = $policy->getConsecutiveFailures();
            $n >= 2 && $this->events->publish('backup.policy_failed', ['policy' => $policy->getName(), 'target' => implode(', ', array_map(static fn (BackupTarget $t) => $t->getName(), $targets)), 'code' => $lastCode, 'consecutive' => $n], $this->ids($policy), 'backup.policy_failed:'.$policy->getId().':'.date('Y-m-d'));

            throw new JobFailure('backup_policy.run_failed', ['failed' => $failed, 'ok' => $ok]);
        }

        return ['runs' => $ok];
    }

    private function record(BackupPolicy $policy, BackupTarget $target, ?Environment $environment, ?Backup $backup, string $trigger): BackupRun
    {
        $run = new BackupRun($policy, $target, $environment, $trigger);
        $run->linkBackup($backup);
        $run->line('backup.run.started');
        $this->em->persist($run);
        $this->em->flush();

        return $run;
    }

    private function refreshUsage(BackupTarget $target, ?Environment $environment): void
    {
        try {
            $r = $this->targets->call($target, 'backup.restic.status', [], 'read', null, $environment === null ? null : $this->cells->client($environment));
            $target->recordUsage((int) ($r['storedBytes'] ?? 0), (int) ($r['snapshotCount'] ?? 0));
        } catch (NexusdException) {
            // the figure is a convenience; the backup itself succeeded
        }
    }

    /** @return array<string, mixed> */
    private function restoreTest(BackupPolicy $policy, Job $job, string $trigger): array
    {
        $latest = $this->policies->latestRuns($policy);
        $latest = array_values(array_filter($latest, static fn (BackupRun $r) => $r->getBackup() !== null && $r->getEnvironment() !== null));
        $latest === [] && throw new JobFailure('backup_policy.no_backup_to_test');
        $sample = ($policy->getRestoreTest()['sample'] ?? 'random') === 'random' ? $latest[array_rand($latest)] : $latest[0];
        $backup = $sample->getBackup();
        $environment = $sample->getEnvironment();
        $record = new RestoreTestRecord($backup, $policy, $sample->getTarget(), $trigger);
        $this->em->persist($record);
        $this->em->flush();
        $temporary = 'c-'.strtolower($record->getId());

        try {
            $r = $this->targets->call($sample->getTarget(), 'backup.restic.verify', ['resticSnapshotId' => (string) $sample->getResticSnapshotId(), 'cell' => $temporary], 'read', $job->step('verify'), $this->cells->client($environment));
        } catch (NexusdException $e) {
            $record->finish(false, [['id' => 'restore', 'ok' => false, 'detail' => $e->errorCode]], null);
            $backup->recordRestoreTest(false, [['id' => 'restore', 'ok' => false]]);
            $this->em->flush();
            $this->events->publish('backup.restore_test_failed', $this->params($backup) + ['code' => $e->errorCode], BackupTaker::ids($backup), 'backup.restore_test_failed:'.$record->getId());

            throw $e->isRetryable() ? $e : new JobFailure('backup.restore_test_failed', ['code' => $e->errorCode]);
        } finally {
            try {
                $this->cells->client($environment)->call('cell.delete', ['name' => $temporary], $job->step('cleanup'));
            } catch (NexusdException) {
                // the verify op removes its own copy; a stray cell is reported by the reconciler
            }
        }
        $checks = array_map(static fn (array $c) => ['id' => (string) $c['id'], 'ok' => (bool) $c['ok']] + (isset($c['detail']) ? ['detail' => (string) $c['detail']] : []), $r['checks'] ?? []);
        $passed = (bool) ($r['ok'] ?? false);
        $record->finish($passed, $checks, isset($r['durationSeconds']) ? (float) $r['durationSeconds'] : null);
        $backup->recordRestoreTest($passed, $checks);
        $passed && $policy->recordRestoreTest();
        $policy->scheduleNext($policy->getNextRunAt(), $this->policies->nextRestoreTest($policy->getRestoreTest()));
        $this->em->flush();
        if (!$passed) {
            $this->events->publish('backup.restore_test_failed', $this->params($backup) + ['code' => 'backup.restore_test_failed'], BackupTaker::ids($backup), 'backup.restore_test_failed:'.$record->getId());

            throw new JobFailure('backup.restore_test_failed');
        }
        $this->events->publish('backup.restore_tested', $this->params($backup), BackupTaker::ids($backup), 'backup.restore_tested:'.$record->getId());

        return ['result' => 'passed', 'backupId' => $backup->getId(), 'checks' => $checks];
    }

    /** @param array<string, mixed> $p */
    private function deletePolicy(array $p): ?array
    {
        $policy = $this->em->find(BackupPolicy::class, $p['backupPolicyId'] ?? '');
        if ($policy !== null) { // gone already: a repeated run
            $this->em->remove($policy);
            $this->em->flush();
        }

        return null;
    }

    /** @param array<string, mixed> $p */
    private function deleteTarget(array $p): ?array
    {
        $target = $this->em->find(BackupTarget::class, $p['backupTargetId'] ?? '');
        if ($target !== null) {
            $this->em->remove($target);
            $this->em->flush();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array<string, mixed>
     */
    private function checkTarget(array $p): array
    {
        $target = $this->em->find(BackupTarget::class, $p['backupTargetId'] ?? '') ?? throw new JobFailure('backuptarget.not_found');
        try {
            $r = $this->targets->call($target, 'backup.restic.check', ['readData' => $p['readData'] ?? 'none', 'subsetPercent' => (int) ($p['subsetPercent'] ?? 0)], 'read');
        } catch (NexusdException $e) {
            $e->isRetryable() && throw $e;
            $target->recordCheck(false);
            $this->em->flush();

            throw new JobFailure('backup.repository_corrupt', ['code' => $e->errorCode]);
        }
        $passed = (bool) ($r['ok'] ?? false);
        $target->recordCheck($passed);
        $this->em->flush();
        $passed || throw new JobFailure('backup.repository_corrupt', ['errors' => (int) ($r['errors'] ?? 0)]);

        return ['ok' => true, 'packsChecked' => (int) ($r['packsChecked'] ?? 0), 'durationSeconds' => (float) ($r['durationSeconds'] ?? 0)];
    }

    /** @return array<string, string> */
    private function ids(BackupPolicy $policy): array
    {
        return ['backupPolicyId' => $policy->getId()] + ($policy->customerId() === '' ? [] : ['customerId' => $policy->customerId()]) + ($policy->subscriptionId() === null ? [] : ['subscriptionId' => $policy->subscriptionId()]);
    }

    /** @return array<string, string> */
    private function params(Backup $backup): array
    {
        return ['subscription' => $backup->getSubscription()->getName(), 'label' => $backup->getLabel()];
    }
}
