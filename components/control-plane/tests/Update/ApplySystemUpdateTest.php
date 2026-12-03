<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Entity\Job;
use App\Event\Events;
use App\Job\JobQueue;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Node\Nodes;
use App\System\Settings;
use App\Tests\ApiTestCase;
use App\Update\UpdateChecker;
use App\Update\UpdateRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

/** `system.update`: the job only starts an installer run; its outcome is read from host.info later (contracts/update-feed.md "Ablauf"). */
final class ApplySystemUpdateTest extends ApiTestCase
{
    private \App\Entity\User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        static::getContainer()->get(UpdateChecker::class)->check(); // available 0.2.0
    }

    private function start(string $version = '0.2.0'): Job
    {
        static::getContainer()->get(JobQueue::class)->enqueue('system.update', 'system', 'host', ['version' => $version], null, ['type' => 'system', 'id' => 'host']);
        $this->em->clear();

        return $this->em->getRepository(Job::class)->findOneBy(['type' => 'system.update']);
    }

    private function updateRun(?string $now = null): UpdateRun
    {
        $c = static::getContainer();

        return new UpdateRun($c->get(Settings::class), $c->get(NexusdClients::class), $c->get(Nodes::class), $c->get(Events::class), $c->get(EntityManagerInterface::class), new MockClock($now ?? 'now'));
    }

    /** @return list<string> */
    private function keys(): array
    {
        return array_column($this->items('/notifications', $this->operator), 'key');
    }

    public function testUnsupportedHostFailsTheJobWithoutClaimingSuccess(): void
    {
        $this->nexusd->failures['system.update.apply'] = new NexusdException('update.unsupported_host', 409);

        $job = $this->start();

        self::assertSame('failed', $job->getStatus());
        self::assertSame('update.unsupported_host', $job->getErrorCode());
        self::assertContains('update.failed', $this->keys());
        self::assertNotContains('update.applied', $this->keys());
        self::assertNotNull(static::getContainer()->get(Settings::class)->getJson('update.available'), 'the notice stays');
    }

    public function testOldNexusdWithoutTheOperationIsUnsupported(): void
    {
        $this->nexusd->failures['system.update.apply'] = new NexusdException('op.not_found', 404);

        self::assertSame('update.unsupported_host', $this->start()->getErrorCode());
    }

    public function testRunningUpdateOfAnotherVersionFailsTheJob(): void
    {
        $this->nexusd->installer = true;
        $this->nexusd->update = ['state' => 'running', 'version' => '0.1.5', 'startedAt' => '2026-12-03T03:00:00Z'];
        $this->nexusd->failures['system.update.apply'] = new NexusdException('update.in_progress', 409);

        $job = $this->start();

        self::assertSame('failed', $job->getStatus());
        self::assertSame('update.in_progress', $job->getErrorCode());
        self::assertNotContains('update.applied', $this->keys());
        self::assertNull($this->updateRun()->current());
    }

    public function testRunningUpdateOfTheSameVersionIsAttachedTo(): void
    {
        $this->nexusd->installer = true;
        $this->nexusd->update = ['state' => 'running', 'version' => '0.2.0', 'startedAt' => '2026-12-03T03:00:00Z'];
        $this->nexusd->failures['system.update.apply'] = new NexusdException('update.in_progress', 409);

        $job = $this->start();

        self::assertSame('succeeded', $job->getStatus());
        self::assertSame('waiting', $job->getResult()['phase']);
        self::assertSame('running', $this->updateRun()->current()['state']);
        self::assertNotContains('update.applied', $this->keys());
    }

    public function testImageHostStagedUpdateIsAppliedWithRebootRequired(): void
    {
        $job = $this->start();

        self::assertSame('succeeded', $job->getStatus());
        self::assertNull($this->updateRun()->current());
        $applied = array_values(array_filter($this->items('/notifications', $this->operator), static fn ($n) => $n['key'] === 'update.applied'));
        self::assertCount(1, $applied);
        self::assertTrue($applied[0]['params']['rebootRequired']);
    }

    public function testInstallerRunWaitsThenSucceedsOnce(): void
    {
        $this->nexusd->installer = true;

        $job = $this->start();

        self::assertSame('waiting', $job->getResult()['phase']);
        self::assertNotContains('update.applied', $this->keys());
        self::assertNotNull(static::getContainer()->get(Settings::class)->getJson('update.available'), 'still pending while the installer runs');
        self::assertSame('running', $this->updateRun()->finalize());

        $this->nexusd->update['state'] = 'succeeded';
        $this->nexusd->version = '0.2.0';
        self::assertSame('succeeded', $this->updateRun()->finalize());
        self::assertSame('none', $this->updateRun()->finalize(), 'exactly once');

        self::assertSame(1, count(array_filter($this->keys(), static fn ($k) => $k === 'update.applied')));
        self::assertNull(static::getContainer()->get(Settings::class)->getJson('update.available'));
        $status = $this->api('GET', '/system/updates', $this->operator);
        self::assertSame(['succeeded', '0.2.0'], [$status['run']['state'], $status['run']['version']]);
    }

    public function testInstallerRunFailureIsReportedOnce(): void
    {
        $this->nexusd->installer = true;
        $job = $this->start();

        $this->nexusd->update['state'] = 'failed';
        self::assertSame('failed', $this->updateRun()->finalize());
        self::assertSame('none', $this->updateRun()->finalize());

        self::assertSame(1, count(array_filter($this->keys(), static fn ($k) => $k === 'update.failed')));
        self::assertNotContains('update.applied', $this->keys());
        $this->em->clear();
        $job = $this->em->find(Job::class, $job->getId());
        self::assertSame(['failed', 'update.install_failed'], [$job->getStatus(), $job->getErrorCode()]);
        self::assertSame('failed', $this->api('GET', '/system/updates', $this->operator)['run']['state']);
    }

    public function testNexusdUnreachableDuringRestartIsTolerated(): void
    {
        $this->nexusd->installer = true;
        $this->start();

        $this->nexusd->failures['host.info'] = new NexusdException('nexusd.unavailable', 0);
        self::assertSame('running', $this->updateRun()->finalize());
        self::assertNotContains('update.failed', $this->keys());

        unset($this->nexusd->failures['host.info']);
        $this->nexusd->update['state'] = 'succeeded';
        self::assertSame('succeeded', $this->updateRun()->finalize());
    }

    public function testSwitchedVersionWithoutFailureCountsAsSuccess(): void
    {
        $this->nexusd->installer = true;
        $this->start();

        $this->nexusd->update = null; // an old nexusd record is gone, the current link already points to the target
        $this->nexusd->version = '0.2.0';

        self::assertSame('succeeded', $this->updateRun()->finalize());
    }

    public function testDeadlineFailsTheRun(): void
    {
        $this->nexusd->installer = true;
        $this->start();

        self::assertSame('running', $this->updateRun('+29 minutes')->finalize());
        self::assertSame('failed', $this->updateRun('+31 minutes')->finalize());
        self::assertSame('update.timeout', $this->updateRun()->current()['code']);
        self::assertContains('update.failed', $this->keys());
    }
}
