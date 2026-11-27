<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Backup\Cron;
use App\Backup\Retention;

/** External backups: targets (FTP/FTPS opt-in, N5), policies, runs, restore, restore tests, scheduling. */
final class BackupTargetsTest extends HostingTestCase
{
    /** @return array<string, mixed> */
    private function ftp(array $config = [], array $extra = []): array
    {
        return ['name' => 'Offsite FTP', 'type' => 'ftp', 'config' => $config + ['host' => 'ftp.example.net', 'username' => 'backup', 'path' => '/nexus'], 'credentials' => ['write' => ['password' => 'sehr-geheim-123']], 'acknowledgeDeleteRisk' => true] + $extra;
    }

    /** @return array<string, mixed> */
    private function s3(string $name = 'S3'): array
    {
        return ['name' => $name, 'type' => 's3', 'config' => ['provider' => 'minio', 'endpoint' => 'https://s3.example.net', 'bucket' => 'nexus', 'pathStyle' => true], 'credentials' => ['write' => ['accessKeyId' => 'AK', 'secretAccessKey' => 'SK']], 'customerSelectable' => true];
    }

    public function testFtpDefaultsToExplicitTlsAndReturnsTheRecoveryKeyOnce(): void
    {
        $t = $this->api('POST', '/system/backup-targets', $this->operator, $this->ftp());
        self::assertSame(201, $this->statusCode(), json_encode($t));
        self::assertSame('explicit', $t['config']['ftpTls']);
        self::assertSame(21, $t['config']['port']);
        self::assertSame('degraded', $t['status']); // FTP cannot enforce append-only, the operator accepted that
        self::assertGreaterThan(30, strlen((string) $t['recoveryKey']));
        $keys = array_column($this->nexusd->callsOf('backup.restic.init'), 'passphrase');
        self::assertSame($t['recoveryKey'], $keys[0]);
        $codes = array_column($t['warnings'], 'key');
        self::assertContains('backup_target.ftp_cannot_enforce_append_only', $codes);

        $again = $this->api('GET', '/system/backup-targets/'.$t['id'], $this->operator);
        self::assertNull($again['recoveryKey']);
        self::assertStringNotContainsString('sehr-geheim-123', json_encode($again));
        self::assertTrue($again['credentialsSet']['write']);
    }

    public function testPlaintextFtpDoesNotExist(): void
    {
        foreach (['none', 'plain', ''] as $mode) {
            $this->api('POST', '/system/backup-targets', $this->operator, $this->ftp(['ftpTls' => $mode, 'allowPlainFtp' => true]));
            self::assertSame(422, $this->statusCode(), $mode);
        }
        $t = $this->api('POST', '/system/backup-targets', $this->operator, $this->ftp(['ftpTls' => 'implicit']));
        self::assertSame(201, $this->statusCode(), json_encode($t));
        self::assertSame(990, $t['config']['port']);
    }

    public function testWithoutTheDeleteRiskAcknowledgementAFtpTargetStaysUnverified(): void
    {
        $t = $this->api('POST', '/system/backup-targets', $this->operator, ['acknowledgeDeleteRisk' => false] + $this->ftp());
        self::assertSame('unverified', $t['status']);
        $s3 = $this->api('POST', '/system/backup-targets', $this->operator, $this->s3());
        self::assertSame('ok', $s3['status']); // the daily credential cannot delete
        self::assertFalse($s3['capabilities']['delete']);
    }

    public function testValidationAndOperatorOnly(): void
    {
        $this->api('POST', '/system/backup-targets', $this->owner, $this->s3());
        self::assertSame(403, $this->statusCode());
        $bad = $this->s3();
        $bad['config']['host'] = 'x';
        $this->api('POST', '/system/backup-targets', $this->operator, $bad);
        $this->assertProblem(422, 'validation.failed');
        $bad = $this->s3();
        unset($bad['credentials']['write']['secretAccessKey']);
        $this->api('POST', '/system/backup-targets', $this->operator, $bad);
        $this->assertProblem(422, 'validation.failed');
        $this->nexusd->targetTest = ['reachable' => false, 'write' => false, 'read' => false, 'deleteDenied' => null];
        $this->api('POST', '/system/backup-targets', $this->operator, $this->s3());
        $this->assertProblem(502, 'backup_target.unreachable');
        self::assertSame(0, $this->api('GET', '/system/backup-targets', $this->operator)['total']);
    }

    public function testTestUpdateRepositoryCheckAndDelete(): void
    {
        $t = $this->api('POST', '/system/backup-targets', $this->operator, $this->s3());
        $r = $this->api('POST', '/system/backup-targets/'.$t['id'].'/test', $this->operator);
        self::assertTrue($r['ok']);
        self::assertContains('delete_denied', array_column($r['checks'], 'id'));
        $u = $this->api('PATCH', '/system/backup-targets/'.$t['id'], $this->operator, ['name' => 'Neu', 'type' => 's3', 'config' => ['region' => 'eu']]);
        self::assertSame('Neu', $u['name']);
        $this->api('PATCH', '/system/backup-targets/'.$t['id'], $this->operator, ['type' => 'ftp']);
        self::assertSame(422, $this->statusCode());
        $repo = $this->api('GET', '/system/backup-targets/'.$t['id'].'/repository', $this->operator);
        self::assertSame($t['id'], $repo['targetId']);
        $job = $this->api('POST', '/system/backup-targets/'.$t['id'].'/repository/check', $this->operator, ['readData' => 'subset', 'subsetPercent' => 10]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('passed', $this->api('GET', '/system/backup-targets/'.$t['id'].'/repository', $this->operator)['lastCheckResult']);

        $plan = $this->api('DELETE', '/system/backup-targets/'.$t['id'], $this->operator);
        self::assertSame('backup_target.delete', $plan['action']);
        $job = $this->api('DELETE', '/system/backup-targets/'.$t['id'], $this->operator, ['confirm' => true]);
        self::assertSame('succeeded', $job['status']);
        $this->api('GET', '/system/backup-targets/'.$t['id'], $this->operator);
        self::assertSame(404, $this->statusCode());
    }

    /** @return array{array<string, mixed>, array<string, mixed>} target, policy */
    private function policy(array $body = []): array
    {
        $t = $this->api('POST', '/system/backup-targets', $this->operator, $this->s3());
        $p = $this->api('POST', '/backup-policies', $this->owner, $body + [
            'name' => 'Nachts', 'scope' => ['type' => 'environment', 'id' => $this->environment->getId()], 'schedule' => ['frequency' => 'daily', 'at' => '03:30', 'timezone' => 'Europe/Berlin'],
            'retention' => ['hourly' => 0, 'daily' => 7, 'weekly' => 1, 'monthly' => 0], 'targetIds' => [$t['id']],
        ]);

        return [$t, $p];
    }

    public function testPolicyRunHistoryAndRule321(): void
    {
        [$t, $p] = $this->policy();
        self::assertSame(201, $this->statusCode(), json_encode($p));
        self::assertSame('30 3 * * *', $p['schedule']['cron']);
        self::assertNotNull($p['nextRunAt']);
        self::assertFalse($p['rule321']['satisfied']);

        $job = $this->api('POST', '/backup-policies/'.$p['id'].'/run', $this->owner);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $runs = $this->api('GET', '/backup-runs?policyId='.$p['id'], $this->owner);
        self::assertSame(1, $runs['total']);
        $run = $runs['items'][0];
        self::assertSame('succeeded', $run['status']);
        self::assertSame(12, $run['filesNew']);
        self::assertNotNull($run['backupId']);
        self::assertSame($run['id'], $this->api('GET', '/backup-runs/'.$run['id'], $this->owner)['id']);
        self::assertTrue($this->api('GET', '/backup-policies/'.$p['id'], $this->owner)['rule321']['satisfied']);
        self::assertSame('ok', $this->api('GET', '/backup-policies/'.$p['id'], $this->owner)['status']);

        // customer B sees nothing
        self::assertSame(0, $this->api('GET', '/backup-runs', $this->other)['total']);
        $this->api('GET', '/backup-policies/'.$p['id'], $this->other);
        self::assertSame(404, $this->statusCode());

        $overview = $this->api('GET', '/storage/overview', $this->operator);
        self::assertSame(1, $overview['totals']['targets']);
        self::assertGreaterThan(0, $this->api('GET', '/storage/overview?groupBy=project', $this->operator)['totals']['usedBytes']);
    }

    public function testFilesBrowseAndRestoreModes(): void
    {
        [$t, $p] = $this->policy();
        $this->api('POST', '/backup-policies/'.$p['id'].'/run', $this->owner);
        $run = $this->api('GET', '/backup-runs', $this->owner)['items'][0];
        $files = $this->api('GET', '/backups/'.$run['backupId'].'/files?path=/', $this->owner);
        self::assertSame(['app', 'index.html'], array_column($files['items'], 'name'));
        $this->api('GET', '/backups/'.$run['backupId'].'/files?path=/../etc', $this->owner);
        self::assertSame(422, $this->statusCode());

        // files need a source target and paths
        $this->api('POST', '/backups/'.$run['backupId'].'/restore', $this->owner, ['mode' => 'files', 'paths' => ['/index.html'], 'confirm' => true]);
        $this->assertProblem(422, 'backup.restore_source_required');
        $plan = $this->api('POST', '/backups/'.$run['backupId'].'/restore', $this->owner, ['mode' => 'files', 'paths' => ['/index.html'], 'sourceTargetId' => $t['id']]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('plan.restore_files', $plan['steps'][1]['key']);
        $job = $this->api('POST', '/backups/'.$run['backupId'].'/restore', $this->owner, ['mode' => 'files', 'paths' => ['/index.html'], 'sourceTargetId' => $t['id'], 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $restore = $this->nexusd->callsOf('backup.restic.restore');
        self::assertSame('files', $restore[0]['to']['mode']);
        self::assertSame(['/index.html'], $restore[0]['to']['paths']);

        // into a new environment
        $job = $this->api('POST', '/backups/'.$run['backupId'].'/restore', $this->owner, ['mode' => 'new_environment', 'targetEnvironmentName' => 'wiederhergestellt', 'sourceTargetId' => $t['id'], 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $envs = $this->api('GET', '/projects/'.$this->environment->projectId().'/environments', $this->owner);
        self::assertContains('wiederhergestellt', array_column($envs['items'], 'name'));
    }

    public function testFailedRestoreIntoANewEnvironmentLeavesNoProvisioningEnvironment(): void
    {
        [$t] = $this->policy();
        $p = $this->api('GET', '/backup-policies', $this->owner)['items'][0];
        $this->api('POST', '/backup-policies/'.$p['id'].'/run', $this->owner);
        $run = $this->api('GET', '/backup-runs', $this->owner)['items'][0];
        $this->nexusd->failures['backup.restic.restore'] = new \App\Nexusd\NexusdException('backup.path_not_found', 400);
        $job = $this->api('POST', '/backups/'.$run['backupId'].'/restore', $this->owner, ['mode' => 'new_environment', 'targetEnvironmentName' => 'kaputt', 'sourceTargetId' => $t['id'], 'confirm' => true]);
        self::assertSame('failed', $job['status'], json_encode($job));
        $envs = $this->api('GET', '/projects/'.$this->environment->projectId().'/environments', $this->owner)['items'];
        $broken = array_values(array_filter($envs, static fn (array $e) => $e['name'] === 'kaputt'));
        // the real host kept it "provisioning": it could not be deleted and used up the environment limit
        self::assertSame('error', $broken[0]['status'] ?? null);

        // deleted (marked) environments do not count against maxEnvironmentsPerProject, like at POST /environments (the real host refused a retry)
        $this->api('DELETE', '/environments/'.$broken[0]['id'], $this->owner, ['confirm' => true]);
        unset($this->nexusd->failures['backup.restic.restore']);
        $job = $this->api('POST', '/backups/'.$run['backupId'].'/restore', $this->owner, ['mode' => 'new_environment', 'targetEnvironmentName' => 'zweiter-versuch', 'sourceTargetId' => $t['id'], 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
    }

    public function testRestoreTestRecordsAResultAndCountsTheBackup(): void
    {
        [, $p] = $this->policy();
        $this->api('POST', '/backup-policies/'.$p['id'].'/restore-test', $this->owner);
        $this->assertProblem(409, 'backup_policy.no_backup_to_test');
        $this->api('POST', '/backup-policies/'.$p['id'].'/run', $this->owner);
        $job = $this->api('POST', '/backup-policies/'.$p['id'].'/restore-test', $this->owner);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $tests = $this->api('GET', '/restore-tests?result=passed', $this->owner);
        self::assertSame(1, $tests['total']);
        self::assertSame('manual', $tests['items'][0]['trigger']);
        self::assertNotNull($this->api('GET', '/backup-policies/'.$p['id'], $this->owner)['lastRestoreTestAt']);

        $this->nexusd->verify = ['ok' => false, 'checks' => [['id' => 'database.answers', 'ok' => false]]];
        $job = $this->api('POST', '/backup-policies/'.$p['id'].'/restore-test', $this->owner);
        self::assertSame('failed', $job['status']);
        self::assertSame(1, $this->api('GET', '/restore-tests?result=failed', $this->owner)['total']);
    }

    public function testPolicyRulesRetentionAndPlan(): void
    {
        [$t, $p] = $this->policy();
        $this->api('PATCH', '/backup-policies/'.$p['id'], $this->owner, ['retention' => ['monthly' => 12]]);
        $this->assertProblem(422, 'backup_policy.retention_exceeds_plan'); // the plan keeps 14 days
        $this->api('PATCH', '/backup-policies/'.$p['id'], $this->owner, ['retention' => ['daily' => 3]]);
        $this->assertProblem(409, 'backup_policy.retention_reduction_unconfirmed');
        $u = $this->api('PATCH', '/backup-policies/'.$p['id'], $this->owner, ['retention' => ['daily' => 3], 'confirmRetentionReduction' => true, 'enabled' => false]);
        self::assertSame(3, $u['retention']['daily']);
        self::assertSame('paused', $u['status']);
        $pre = $this->api('POST', '/backup-policies/'.$p['id'].'/retention-preview', $this->owner, ['retention' => ['daily' => 1]]);
        self::assertSame(['keep' => 0, 'remove' => 0], ['keep' => $pre['keep'], 'remove' => $pre['remove']]);

        $this->api('POST', '/backup-policies', $this->owner, ['name' => 'x', 'scope' => ['type' => 'system'], 'schedule' => ['cron' => '0 * * * *'], 'retention' => ['daily' => 1], 'targetIds' => [$t['id']]]);
        self::assertSame(403, $this->statusCode()); // the whole server: operators only
        $sys = $this->api('POST', '/backup-policies', $this->operator, ['name' => 'Server', 'scope' => ['type' => 'system'], 'schedule' => ['cron' => '0 4 * * 0'], 'retention' => ['daily' => 7], 'targetIds' => [$t['id']], 'includeMail' => true]);
        self::assertSame(201, $this->statusCode(), json_encode($sys));
        self::assertTrue($sys['includeMail']);
        $this->api('POST', '/backup-policies', $this->operator, ['name' => 'Server2', 'scope' => ['type' => 'system'], 'schedule' => ['cron' => '* * * * *'], 'retention' => ['daily' => 7], 'targetIds' => [$t['id']]]);
        self::assertSame(422, $this->statusCode()); // not every minute
        $this->api('POST', '/backup-policies/'.$sys['id'].'/run', $this->operator);
        self::assertSame(202, $this->statusCode());
        $sysRuns = $this->api('GET', '/backup-runs?policyId='.$sys['id'], $this->operator);
        self::assertSame('succeeded', $sysRuns['items'][0]['status']);
        self::assertSame('platform', $this->nexusd->callsOf('backup.restic.backup')[0]['cell']);

        // customers cannot pick targets that are not released
        $hidden = $this->api('POST', '/system/backup-targets', $this->operator, ['customerSelectable' => false] + $this->s3('Intern'));
        $avail = $this->api('GET', '/backup-policies/available-targets', $this->owner);
        self::assertNotContains($hidden['id'], array_column($avail['items'], 'id'));
        self::assertArrayNotHasKey('config', $avail['items'][0]);
        $this->api('PATCH', '/backup-policies/'.$p['id'], $this->owner, ['targetIds' => [$hidden['id']]]);
        self::assertSame(422, $this->statusCode());

        $this->api('DELETE', '/system/backup-targets/'.$t['id'], $this->operator);
        $this->assertProblem(409, 'backup_target.in_use');
    }

    public function testTheSchedulerStartsDuePoliciesOnce(): void
    {
        [, $p] = $this->policy();
        $scheduler = static::getContainer()->get(\App\Backup\BackupScheduler::class);
        self::assertSame(0, $scheduler->run()['runs']);
        self::assertSame(1, $scheduler->run(new \DateTimeImmutable('+2 days'))['runs']);
        self::assertSame(1, $this->api('GET', '/backup-runs', $this->owner)['total']);
        self::assertSame(0, $scheduler->run(new \DateTimeImmutable('+2 days'))['runs']); // the next date moved on
    }

    public function testCronAndRetentionMath(): void
    {
        $from = new \DateTimeImmutable('2026-03-01 10:00:00', new \DateTimeZone('UTC'));
        self::assertSame('2026-03-02 03:30', Cron::next('30 3 * * *', $from, 'UTC')->format('Y-m-d H:i'));
        self::assertSame('2026-03-01 10:15', Cron::next('*/15 * * * *', $from, 'UTC')->format('Y-m-d H:i'));
        self::assertSame('2026-03-08 04:00', Cron::next('0 4 * * 0', $from, 'UTC')->format('Y-m-d H:i')); // Sunday
        self::assertSame('2026-04-01 02:00', Cron::next(Cron::fromFrequency(['frequency' => 'monthly', 'at' => '02:00', 'dayOfMonth' => 1]), $from, 'UTC')->format('Y-m-d H:i'));
        self::assertNull(Cron::next('0 0 31 2 *', $from, 'UTC'));
        self::assertCount(8, Cron::upcoming('0 * * * *', $from, 'UTC', 8));
        $this->expectException(\App\Api\ProblemException::class);
        Cron::assertValid('61 * * * *');
    }

    public function testRetentionKeepsTheNewestPerPeriod(): void
    {
        $times = [];
        for ($i = 0; $i < 10; ++$i) {
            $times[] = new \DateTimeImmutable("2026-03-10 12:00:00 -{$i} days");
            $times[] = new \DateTimeImmutable("2026-03-10 03:00:00 -{$i} days");
        }
        $r = Retention::preview($times, ['hourly' => 0, 'daily' => 3, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0]);
        self::assertSame(3, $r['keep']);
        self::assertSame(17, $r['remove']);
        self::assertTrue(Retention::reduces(['daily' => 7], ['daily' => 3]));
        self::assertFalse(Retention::reduces(['daily' => 3], ['daily' => 7]));
        self::assertSame(186, Retention::horizonDays(['monthly' => 6, 'daily' => 7]));
    }
}
