<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Backup;
use App\Entity\Subscription;
use App\Entity\User;
use App\Nexusd\NexusdException;
use App\Reconcile\Reconciler;
use App\Security\Role;
use App\Tests\ApiTestCase;

final class BackupTest extends ApiTestCase
{
    private User $owner;
    private Subscription $subscription;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->subscription = $this->subscription($this->customer('Demo', $this->owner), 'demo');
        $this->path = "/subscriptions/{$this->subscription->getId()}/backups";
    }

    private function backup(string $label = 'manual'): array
    {
        $job = $this->api('POST', $this->path, $this->owner, ['label' => $label]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('backup', $job['resource']['type']);

        return $this->api('GET', '/backups/'.$job['resource']['id'], $this->owner);
    }

    public function testCreateListAndRestorePlan(): void
    {
        $backup = $this->backup('Vor dem Umbau');
        self::assertSame(['ready', 'manual', null, null], [$backup['status'], $backup['kind'], $backup['restoreTestedAt'], $backup['restoreTestResult']]);
        self::assertSame(['Vor dem Umbau'], array_column($this->items($this->path.'?kind=manual', $this->owner), 'label'));
        self::assertSame('backup.created', $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['key' => 'backup.created'])?->getKey()); // event only: no notification
        self::assertSame([], $this->items('/notifications', $this->owner));

        $plan = $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['plan.backup_before', 'plan.restore_backup'], array_column($plan['steps'], 'key'));
        self::assertNull($this->nexusd->restored);

        $this->api('POST', "/backups/{$backup['id']}/restore", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame($this->em->find(Backup::class, $backup['id'])->getNexusdId(), $this->nexusd->restored);
        self::assertContains('pre-restore', array_column($this->items($this->path, $this->owner), 'kind'));
    }

    public function testBackupOnlyCountsAfterARestoreTest(): void
    {
        $backup = $this->backup();
        $other = $this->backup('second');

        $job = $this->api('POST', "/backups/{$backup['id']}/restore-test", $this->owner);
        self::assertSame('succeeded', $job['status']);
        $tested = $this->api('GET', '/backups/'.$backup['id'], $this->owner);
        self::assertNotNull($tested['restoreTestedAt']);
        self::assertSame('passed', $tested['restoreTestResult']);
        self::assertNull($this->api('GET', '/backups/'.$other['id'], $this->owner)['restoreTestedAt']);
        self::assertSame($tested['restoreTestedAt'], $this->api('GET', "/subscriptions/{$this->subscription->getId()}", $this->owner)['usage']['lastRestoreTestAt']);
        self::assertSame(['cell.export', 'cell.import'], array_values(array_intersect($this->nexusd->log, ['cell.export', 'cell.import'])));
        self::assertArrayNotHasKey('demo-rt', $this->nexusd->cells, 'the temporary copy is gone');
        self::assertArrayHasKey('demo', $this->nexusd->cells, 'the live cell is untouched');

        // the last verified backup is protected, others are not
        $this->api('DELETE', '/backups/'.$backup['id'], $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'backup.last_verified');
        $this->api('DELETE', '/backups/'.$other['id'], $this->owner);
        self::assertTrue($this->api('DELETE', '/backups/'.$other['id'], $this->owner)['destructive']);
        $this->api('DELETE', '/backups/'.$other['id'], $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertCount(1, $this->items($this->path, $this->owner));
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
        self::assertArrayNotHasKey('demo-rt', $this->nexusd->cells);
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
        $this->member($editor, $this->subscription, Role::Editor);
        $this->api('POST', $this->path, $editor);
        self::assertSame(403, $this->statusCode());
        self::assertSame([], $this->items($this->path, $editor));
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
        self::assertEqualsCanonicalizing(['proven', 'newest'], array_column($this->items($this->path, $this->owner), 'label'));
    }
}
