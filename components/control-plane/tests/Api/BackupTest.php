<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\User;
use App\Nexusd\NexusdException;
use App\Reconcile\Reconciler;
use App\Security\Role;
use App\Tests\ApiTestCase;

final class BackupTest extends ApiTestCase
{
    private User $owner;
    private Environment $environment;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->path = "/environments/{$this->environment->getId()}/backups";
    }

    private function backup(string $label = 'manual'): array
    {
        $job = $this->api('POST', $this->path, $this->owner, ['label' => $label]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('backup', $job['resource']['type']);

        return $this->api('GET', '/backups/'.$job['resource']['id'], $this->owner);
    }

    private function database(): array
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        self::assertSame('succeeded', $job['status']);

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    public function testCreateListAndRestorePlanShowsWhatIsLost(): void
    {
        $backup = $this->backup('Vor dem Umbau');
        self::assertSame(['ready', 'manual', null, null, 'crash'], [$backup['status'], $backup['kind'], $backup['restoreTestedAt'], $backup['restoreTestResult'], $backup['consistency']]);
        self::assertSame($this->environment->getId(), $backup['environmentId']);
        self::assertSame(['Vor dem Umbau'], array_column($this->items('/backups?kind=manual&environmentId='.$this->environment->getId(), $this->owner), 'label'));
        self::assertSame('backup.created', $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['key' => 'backup.created'])?->getKey()); // event only: no notification
        self::assertSame([], $this->items('/notifications', $this->owner));

        $plan = $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.backup_before', 'plan.impact', 'plan.restore_backup'], array_column($plan['steps'], 'key'));
        self::assertSame(['changedFiles' => 12, 'newFiles' => 3, 'removedFiles' => 1, 'newDatabaseRows' => null], $plan['steps'][1]['params']);
        self::assertTrue($plan['impact']['preRestoreBackup']);
        self::assertNull($this->nexusd->restored);

        $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame($this->em->find(Backup::class, $backup['id'])->getNexusdId(), $this->nexusd->restored);
        self::assertContains('pre-restore', array_column($this->items('/backups', $this->owner), 'kind'), 'nexusd snapshots the present state first, we keep it');
    }

    public function testTheImpactNamesDatabaseRows(): void
    {
        $db = $this->database();
        $backup = $this->backup();
        $impact = $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner)['impact'];

        self::assertSame(40, $impact['newDatabaseRows']);
        self::assertSame([['serviceId' => $db['id'], 'engine' => 'postgres', 'newRows' => 40]], $impact['databases']);
    }

    public function testDatabasesAreQuiescedAndWithoutAHookTheBackupIsCrashConsistent(): void
    {
        $this->database();
        $application = $this->backup('with hook');
        self::assertSame('application', $application['consistency']);
        self::assertTrue($this->nexusd->callsOf('snapshot.create')[count($this->nexusd->callsOf('snapshot.create')) - 1]['quiesce']);

        $this->nexusd->consistency = 'crash';
        $crash = $this->backup('no hook');
        self::assertSame('crash', $crash['consistency']);
        self::assertCount(1, $this->items('/backups?consistency=crash', $this->owner));
        self::assertNotNull($this->em->getRepository(\App\Entity\Event::class)->findOneBy(['key' => 'backup.crash_consistent']));
    }

    /** Host E2E 2026-11-25: when nexusd cannot say what a restore loses, the plan has no impact step (was HTTP 500) */
    public function testRestorePlanWithoutImpactWhenNexusdCannotDiff(): void
    {
        $backup = $this->backup('Ohne Diff');
        $this->nexusd->failures['snapshot.diff'] = new NexusdException('op.invalid', 400);
        $plan = $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.backup_before', 'plan.restore_backup'], array_column($plan['steps'], 'key'));
        self::assertNull($plan['impact']);
    }

    public function testBackupOnlyCountsAfterARestoreTest(): void
    {
        $this->database();
        $backup = $this->backup();
        $other = $this->backup('second');

        $job = $this->api('POST', "/backups/{$backup['id']}/restore-test", $this->owner);
        self::assertSame('succeeded', $job['status']);
        $tested = $this->api('GET', '/backups/'.$backup['id'], $this->owner);
        self::assertNotNull($tested['restoreTestedAt']);
        self::assertSame('passed', $tested['restoreTestResult']);
        self::assertSame(['cell.imported', 'database.starts', 'database.answers'], array_column($tested['restoreTestChecks'], 'id'));
        self::assertSame([true], array_unique(array_column($tested['restoreTestChecks'], 'ok')));
        self::assertNull($this->api('GET', '/backups/'.$other['id'], $this->owner)['restoreTestedAt']);
        self::assertSame($tested['restoreTestedAt'], $this->api('GET', "/subscriptions/{$this->environment->subscriptionId()}", $this->owner)['usage']['lastRestoreTestAt']);
        self::assertSame(['cell.export', 'cell.import'], array_values(array_intersect($this->nexusd->log, ['cell.export', 'cell.import'])));
        $temporary = 'c-'.strtolower($backup['id']);
        self::assertSame('pending_deletion', $this->nexusd->cells[$temporary]['state'], 'the temporary copy is marked for deletion');
        self::assertSame('running', $this->nexusd->cells[$this->environment->cellId()]['state'], 'the live cell is untouched');

        // the last verified backup is protected, others are not; deleting needs the second signature
        $this->api('DELETE', '/backups/'.$backup['id'], $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'backup.last_verified');
        $plan = $this->api('DELETE', '/backups/'.$other['id'], $this->owner);
        self::assertTrue($plan['destructive']);
        self::assertContains('plan.second_signature', array_column($plan['steps'], 'key'));
        $this->api('DELETE', '/backups/'.$other['id'], $this->owner, ['confirm' => true]);
        $this->assertProblem(403, 'approval.required');
        $this->api('DELETE', '/backups/'.$other['id'], $this->owner, ['confirm' => true] + $this->approval($this->owner, 'snapshot.delete', ['type' => 'backup', 'id' => $other['id']]));
        self::assertSame(202, $this->statusCode());
        self::assertSame($this->authenticator($this->owner)->credentialId, $this->nexusd->approvals[array_search('snapshot.delete', $this->nexusd->log, true)]['credentialId'], 'the assertion reaches nexusd unchanged');
        self::assertCount(1, $this->items('/backups', $this->owner)); // the proven backup remains
    }

    public function testARestoreTestFailsWhenTheDatabaseDoesNotAnswer(): void
    {
        $db = $this->database();
        $backup = $this->backup();
        $this->nexusd->services[$this->environment->cellId()]['s-'.strtolower($db['id'])]['health'] = 'unhealthy';

        $job = $this->api('POST', "/backups/{$backup['id']}/restore-test", $this->owner);
        self::assertSame('failed', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status']);
        $after = $this->api('GET', '/backups/'.$backup['id'], $this->owner);
        self::assertSame(['failed', null], [$after['restoreTestResult'], $after['restoreTestedAt']]);
        self::assertContains(['id' => 'database.answers', 'ok' => false, 'detail' => 'db'], $after['restoreTestChecks']);
        self::assertContains('backup.restore_test_failed', array_column($this->items('/notifications', $this->owner), 'key'));
    }

    public function testFailedRestoreTestIsReported(): void
    {
        $backup = $this->backup();
        $this->nexusd->failures['cell.import'] = new NexusdException('op.invalid', 400);

        $job = $this->api('POST', "/backups/{$backup['id']}/restore-test", $this->owner);
        self::assertSame('failed', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status']);
        $after = $this->api('GET', '/backups/'.$backup['id'], $this->owner);
        self::assertSame(['failed', null], [$after['restoreTestResult'], $after['restoreTestedAt']]);
        self::assertContains('backup.restore_test_failed', array_column($this->items('/notifications', $this->owner), 'key'));
    }

    public function testFailedBackupIsReportedAndRestoreNeedsAReadyBackup(): void
    {
        $this->nexusd->failures['snapshot.create'] = new NexusdException('op.invalid', 400);
        $job = $this->api('POST', $this->path, $this->owner, []);
        $backup = $this->api('GET', '/backups/'.$job['resource']['id'], $this->owner);
        self::assertSame('failed', $backup['status']);
        self::assertContains('backup.failed', array_column($this->items('/notifications', $this->owner), 'key'));

        $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner);
        $this->assertProblem(409, 'backup.not_ready');
        $this->api('POST', "/backups/{$backup['id']}/restore-test", $this->owner);
        $this->assertProblem(409, 'backup.not_ready');
    }

    public function testOnlyDevelopersAndUpManageBackups(): void
    {
        $editor = $this->user('ed@example.test');
        $this->member($editor, $this->environment->getSubscription(), Role::Editor);
        $this->api('POST', $this->path, $editor);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/backups', $editor);
        self::assertSame(200, $this->statusCode()); // reading is allowed
    }

    public function testRetentionKeepsTheNewestAndTheLastProvenBackup(): void
    {
        $old = $this->backup('old');
        $proven = $this->backup('proven');
        $this->api('POST', "/backups/{$proven['id']}/restore-test", $this->owner);
        $newest = $this->backup('newest');
        foreach ([$old, $proven, $newest] as $b) {
            $this->em->getConnection()->executeStatement('UPDATE backups SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-30 days'))->format('Y-m-d H:i:s'), $b['id']]);
        }
        $this->em->getConnection()->executeStatement('UPDATE backups SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'), $newest['id']]);
        $this->em->clear();

        static::getContainer()->get(Reconciler::class)->run(); // retention: 14 days
        self::assertEqualsCanonicalizing(['proven', 'newest'], array_column($this->items('/backups', $this->owner), 'label'));
    }

    public function testBackupDownloadGivesAOneTimeLinkWithTheChecksum(): void
    {
        $backup = $this->backup();
        $link = $this->api('POST', "/backups/{$backup['id']}/download", $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($link));
        self::assertSame(64, strlen($link['sha256']));
        self::assertStringStartsWith('/api/v1/downloads/', $link['url']);
    }
}
