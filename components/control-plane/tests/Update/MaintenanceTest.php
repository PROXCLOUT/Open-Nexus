<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Audit\Audit;
use App\Entity\AuditEvent;
use App\Entity\Job;
use App\Job\JobQueue;
use App\Event\Events;
use App\Notification\QuietHours;
use App\System\Settings;
use App\Tests\ApiTestCase;
use App\Update\MaintenanceRunner;
use App\Update\MaintenanceSettings;
use App\Update\MaintenanceWindow;
use App\Update\UpdateChecker;
use Symfony\Component\Clock\MockClock;

final class MaintenanceTest extends ApiTestCase
{
    private function runner(string $now): MaintenanceRunner
    {
        $c = static::getContainer();
        $clock = new MockClock($now);

        return new MaintenanceRunner(
            $c->get(UpdateChecker::class),
            new MaintenanceSettings($c->get(Settings::class)),
            $c->get(JobQueue::class),
            $c->get(Events::class),
            $c->get(Audit::class),
            $this->em,
            $clock,
        );
    }

    /** @return array{0: \App\Entity\User, 1: \App\Entity\User} operator, customer owner */
    private function setUpWorld(bool $autoApply = true): array
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $this->subscription($this->customer('Demo', $owner), 'demo');
        $this->api('PUT', '/system/maintenance', $operator, [
            'window' => ['weekday' => null, 'start' => '03:00', 'durationMinutes' => 60, 'timezone' => 'UTC'],
            'autoApplySecurity' => $autoApply,
        ]);
        self::assertSame(200, $this->statusCode());
        static::getContainer()->get(UpdateChecker::class)->check(); // stable 0.2.0 is a security release

        return [$operator, $owner];
    }

    private function updateJobs(): array
    {
        return $this->em->getRepository(Job::class)->findBy(['type' => 'system.update']);
    }

    public function testSecurityUpdateIsAppliedInsideTheWindow(): void
    {
        [$operator, $owner] = $this->setUpWorld();

        $runner = $this->runner('2026-11-23 03:10:00 UTC');
        self::assertSame('started', $runner->run());
        self::assertSame('none', $runner->run()); // applied meanwhile (sync queue in tests): nothing left to do

        $jobs = $this->updateJobs();
        self::assertCount(1, $jobs);
        self::assertSame('system', $jobs[0]->getActor());
        self::assertSame('succeeded', $jobs[0]->toArray()['status']);

        $audit = $this->em->getRepository(AuditEvent::class)->findBy(["action" => "system.update.auto"]);
        self::assertCount(1, $audit);
        self::assertSame("system", $audit[0]->toArray()["actor"]["type"]);
        self::assertSame('plan.apply_update', $audit[0]->toArray()["metadata"]["plan"]["steps"][0]["key"]);

        $keys = array_column($this->items('/notifications', $operator), 'key');
        self::assertContains('update.auto_scheduled', $keys);
        self::assertContains('update.applied', $keys);
    }

    public function testNothingHappensOutsideTheWindowButCustomersAreWarned(): void
    {
        [$operator, $owner] = $this->setUpWorld();

        self::assertSame('scheduled', $this->runner('2026-11-23 12:00:00 UTC')->run());
        self::assertSame('scheduled', $this->runner('2026-11-23 12:05:00 UTC')->run());

        self::assertSame([], $this->updateJobs());
        $scheduled = array_values(array_filter($this->items('/notifications', $owner), static fn ($n) => $n['key'] === 'maintenance.scheduled'));
        self::assertCount(1, $scheduled); // once, not per run
        self::assertSame(['start' => '2026-11-24T03:00:00Z'], $scheduled[0]['params']);
        self::assertSame('customer', $scheduled[0]['audience']);
        $auto = array_values(array_filter($this->items('/notifications', $operator), static fn ($n) => $n['key'] === 'update.auto_scheduled'));
        self::assertSame(['version' => '0.2.0', 'start' => '2026-11-24T03:00:00Z'], $auto[0]['params']);
    }

    public function testPostponingHoldsBackTheAutomaticUpdateButNotTheNotice(): void
    {
        [$operator, $owner] = $this->setUpWorld();
        $until = (new \DateTimeImmutable('+10 days'))->format('Y-m-d\\TH:i:s\\Z');

        $status = $this->api('POST', '/system/updates/postpone', $operator, ['until' => $until, 'reason' => 'Release freeze']);
        self::assertSame(200, $this->statusCode());
        self::assertSame([$until, 'security_only'], [$status['postponedUntil'], $status['autoApply']]);
        self::assertSame('0.2.0', $status['available']['version'], 'the notice stays');
        self::assertContains('update.postponed', array_column($this->items('/notifications', $operator), 'key'));

        $now = gmdate('Y-m-d H:i:s').' UTC';
        self::assertSame('postponed', $this->runner($now)->run());
        self::assertSame([], $this->updateJobs());
        self::assertSame([], array_filter($this->items('/notifications', $operator), static fn ($n) => $n['key'] === 'update.auto_scheduled'), 'nothing is announced while it is held back');

        $cleared = $this->api('DELETE', '/system/updates/postpone', $operator);
        self::assertNull($cleared['postponedUntil']);
        self::assertNotSame('postponed', $this->runner($now)->run());

        $this->api('POST', '/system/updates/postpone', $operator, ['until' => (new \DateTimeImmutable('+31 days'))->format(DATE_ATOM)]);
        $this->assertProblem(422, 'update.postpone_too_long');
        $this->api('POST', '/system/updates/postpone', $operator, ['until' => '2020-01-01T00:00:00Z']);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/system/updates/postpone', $owner, ['until' => $until]);
        self::assertSame(403, $this->statusCode());
        self::assertSame('security_only', $this->api('GET', '/system/updates', $operator)['autoApply']);
    }

    public function testDisabledAutoApplyDoesNothing(): void
    {
        [$operator, $owner] = $this->setUpWorld(autoApply: false);

        self::assertSame('disabled', $this->runner('2026-11-23 03:10:00 UTC')->run());

        self::assertSame([], $this->updateJobs());
        self::assertNotContains('update.auto_scheduled', array_column($this->items('/notifications', $operator), 'key'));
        self::assertSame([], $this->items('/notifications', $owner));
    }

    public function testMaintenanceSettingsApi(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');

        $default = $this->api('GET', '/system/maintenance', $operator);
        self::assertTrue($default['autoApplySecurity']);
        self::assertNull($default['window']['weekday']);

        $this->api('GET', '/system/maintenance', $owner);
        self::assertSame(403, $this->statusCode());
        $this->api('PUT', '/system/maintenance', $operator, ['window' => ['weekday' => 9, 'start' => '03:00', 'durationMinutes' => 60, 'timezone' => 'UTC'], 'autoApplySecurity' => true]);
        self::assertSame(422, $this->statusCode());
        $saved = $this->api('PUT', '/system/maintenance', $operator, ['window' => ['weekday' => 7, 'start' => '02:30', 'durationMinutes' => 90, 'timezone' => 'Europe/Berlin'], 'autoApplySecurity' => false]);
        self::assertSame(7, $saved['window']['weekday']);
        self::assertSame($saved, $this->api('GET', '/system/maintenance', $operator));
    }

    /** One source of truth: the settings hub (generic section `updates`) and `/system/maintenance` show and change the same values. */
    public function testMaintenanceWindowHasOneSourceOfTruth(): void
    {
        $operator = $this->user('op@example.test', operator: true);

        $this->api('PUT', '/system/maintenance', $operator, ['window' => ['weekday' => 3, 'start' => '04:15', 'durationMinutes' => 120, 'timezone' => 'Europe/Berlin'], 'autoApplySecurity' => false]);
        $section = $this->api('GET', '/system/settings/updates', $operator);
        self::assertSame(3, $section['maintenance']['window']['weekday']);
        self::assertSame('04:15', $section['maintenance']['window']['start']);
        self::assertFalse($section['maintenance']['autoApplySecurity']);

        $this->api('PATCH', '/system/settings/updates', $operator, ['version' => $section['version'], 'changes' => ['maintenance' => ['window' => ['start' => '01:00', 'durationMinutes' => 30]]]]);
        self::assertSame(200, $this->statusCode());
        $viaApi = $this->api('GET', '/system/maintenance', $operator);
        self::assertSame('01:00', $viaApi['window']['start']);
        self::assertSame(30, $viaApi['window']['durationMinutes']);
        self::assertSame(3, $viaApi['window']['weekday']);
        self::assertSame('Europe/Berlin', $viaApi['window']['timezone']);
        self::assertFalse($viaApi['autoApplySecurity']);
    }

    public function testWindowArithmetic(): void
    {
        $weekly = ['weekday' => 7, 'start' => '23:30', 'durationMinutes' => 120, 'timezone' => 'Europe/Berlin']; // Sunday 23:30 to Monday 01:30
        $at = static fn (string $t) => new \DateTimeImmutable($t);

        self::assertTrue(MaintenanceWindow::contains($weekly, $at('2026-11-29 22:45:00 UTC')));  // Sunday 23:45 Berlin
        self::assertTrue(MaintenanceWindow::contains($weekly, $at('2026-11-30 00:15:00 UTC')));  // Monday 01:15 Berlin, window spans midnight
        self::assertFalse(MaintenanceWindow::contains($weekly, $at('2026-11-30 00:45:00 UTC'))); // 01:45 Berlin
        self::assertFalse(MaintenanceWindow::contains($weekly, $at('2026-11-25 22:45:00 UTC'))); // Wednesday
        self::assertSame('2026-11-29T22:30:00+00:00', MaintenanceWindow::nextOrCurrent($weekly, $at('2026-11-25 10:00:00 UTC'))['start']->setTimezone(new \DateTimeZone('UTC'))->format('c'));

        $night = ['start' => '22:00', 'end' => '07:00', 'timezone' => 'UTC'];
        self::assertSame('2026-11-24T07:00:00+00:00', QuietHours::endsAt($night, $at('2026-11-23 23:00:00 UTC'))->format('c'));
        self::assertSame('2026-11-23T07:00:00+00:00', QuietHours::endsAt($night, $at('2026-11-23 06:00:00 UTC'))->format('c'));
        self::assertNull(QuietHours::endsAt($night, $at('2026-11-23 12:00:00 UTC')));
        self::assertNull(QuietHours::endsAt(null, $at('2026-11-23 23:00:00 UTC')));
    }
}
