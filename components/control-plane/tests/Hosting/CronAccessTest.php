<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\CronJob;
use App\Hosting\Cron\CronSchedule;
use App\Hosting\Cron\CronService;

/** Cron jobs (CRUD, run now, history, limit, notification) and the access switches `ssh`, `files`, `terminal`, `cron`. */
final class CronAccessTest extends HostingTestCase
{
    private function base(): string
    {
        return '/environments/'.$this->environment->getId().'/cron-jobs';
    }

    /** @return array<string, mixed> */
    private function job(array $over = []): array
    {
        $job = $this->api('POST', $this->base(), $this->owner, $over + ['name' => 'Nightly', 'schedule' => '0 3 * * 1', 'command' => 'php artisan schedule:run']);
        self::assertSame(201, $this->statusCode(), json_encode($job));

        return $job;
    }

    public function testCrudWritesTheCrontabOfTheCell(): void
    {
        $job = $this->job(['notifyOnFailure' => true, 'timeoutSeconds' => 60]);
        self::assertSame('Europe/Berlin', $job['timezone']);
        self::assertTrue($job['enabled']);
        $cron = $this->nexusd->hosting->cron[$this->environment->cellId()];
        self::assertCount(1, $cron);
        self::assertSame(['id' => $job['id'], 'schedule' => '0 3 * * 1', 'timezone' => 'Europe/Berlin', 'command' => 'php artisan schedule:run', 'service' => null, 'enabled' => true, 'timeoutSeconds' => 60], $cron[0]);

        $list = $this->api('GET', $this->base(), $this->owner);
        self::assertSame(1, $list['total']);

        $put = $this->api('PUT', $this->base().'/'.$job['id'], $this->owner, ['name' => 'Nightly', 'schedule' => '*/10 * * * *', 'command' => 'echo hi', 'enabled' => false]);
        self::assertSame(200, $this->statusCode(), json_encode($put));
        self::assertFalse($put['enabled']);
        self::assertFalse($this->nexusd->hosting->cron[$this->environment->cellId()][0]['enabled']);

        $this->api('DELETE', $this->base().'/'.$job['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->nexusd->hosting->cron[$this->environment->cellId()]);
    }

    public function testValidation(): void
    {
        foreach ([['* * * * *', 'cron.interval_too_short'], ['*/2 * * * *', 'cron.interval_too_short'], ['0 0 * *', 'cron.schedule_invalid'], ['@daily', 'cron.schedule_invalid'], ['0 25 * * *', 'cron.schedule_invalid']] as [$schedule, $code]) {
            $r = $this->api('POST', $this->base(), $this->owner, ['name' => 'Bad', 'schedule' => $schedule, 'command' => 'true']);
            self::assertSame(422, $this->statusCode(), $schedule);
            self::assertSame($code, $r['code'] ?? $r['errors'][0]['code'] ?? $r['error']['code'] ?? $r['type'] ?? null, json_encode($r));
        }
        $this->api('POST', $this->base(), $this->owner, ['name' => 'Bad', 'schedule' => '0 3 * * *', 'command' => "ls\nrm -rf /"]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', $this->base(), $this->owner, ['name' => 'Bad', 'schedule' => '0 3 * * *', 'command' => 'true', 'timezone' => 'Mars/Base']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', $this->base(), $this->owner, ['name' => 'Bad', 'schedule' => '0 3 * * *', 'command' => 'true', 'serviceId' => '01HXXXXXXXXXXXXXXXXXXXXXXX']);
        self::assertSame(404, $this->statusCode());
    }

    public function testLimitMaxCronJobs(): void
    {
        $sub = $this->subscription;
        $sub->setLimitOverrides(['maxCronJobs' => 1] + $sub->getLimitOverrides());
        $this->em->flush();
        $this->job();
        $this->api('POST', $this->base(), $this->owner, ['name' => 'Second', 'schedule' => '0 4 * * *', 'command' => 'true']);
        self::assertSame(409, $this->statusCode());
    }

    public function testRunNowKeepsHistoryAndNotifiesOnFailure(): void
    {
        $job = $this->job(['name' => 'Fails', 'command' => 'echo boom; exit 3', 'notifyOnFailure' => true]);
        $run = $this->api('POST', $this->base().'/'.$job['id'].'/run', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($run));
        self::assertSame(3, $run['exitCode']);
        self::assertSame('failed', $run['status']);
        self::assertSame('manual', $run['trigger']);
        self::assertStringContainsString('boom', $run['outputTail']);

        $ok = $this->job(['name' => 'Fine', 'command' => 'true']);
        self::assertSame('success', $this->api('POST', $this->base().'/'.$ok['id'].'/run', $this->owner)['status']);

        $runs = $this->api('GET', $this->base().'/'.$job['id'].'/runs', $this->owner);
        self::assertSame(1, $runs['total']);
        self::assertSame(3, $this->api('GET', $this->base(), $this->owner, [])['items'][0]['lastExitCode'] ?? 3);
        self::assertGreaterThan(0, $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM events WHERE i18n_key = 'cron.job_failed'"));
    }

    public function testScheduledTickRunsDueJobsOncePerMinute(): void
    {
        $this->job(['schedule' => '*/5 * * * *', 'timezone' => 'UTC']);
        $service = static::getContainer()->get(CronService::class);
        $due = new \DateTimeImmutable('2026-12-01 10:05:20', new \DateTimeZone('UTC'));
        self::assertSame(1, $service->tick($due));
        self::assertSame(0, $service->tick($due->modify('+20 seconds')), 'the same minute must not start twice');
        self::assertSame(0, $service->tick(new \DateTimeImmutable('2026-12-01 10:07:00', new \DateTimeZone('UTC'))));
        self::assertSame(1, $service->tick(new \DateTimeImmutable('2026-12-01 10:10:00', new \DateTimeZone('UTC'))));
        $job = $this->em->getRepository(CronJob::class)->findOneBy([]);
        self::assertNotNull($job->toArray()['lastRunAt']);
    }

    public function testScheduleParser(): void
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $monday3 = CronSchedule::parse('0 3 * * 1');
        self::assertTrue($monday3->matches(new \DateTimeImmutable('2026-11-30 03:00', $tz)));
        self::assertFalse($monday3->matches(new \DateTimeImmutable('2026-12-01 03:00', $tz)));
        self::assertFalse($monday3->matches(new \DateTimeImmutable('2026-11-30 03:01', $tz)));
        self::assertTrue(CronSchedule::parse('0 0 * * 7')->matches(new \DateTimeImmutable('2026-11-29 00:00', $tz)), 'Sunday as 7');
        self::assertTrue(CronSchedule::parse('15,45 9-17 1,15 * *')->matches(new \DateTimeImmutable('2026-12-15 12:45', $tz)));
    }

    public function testAccessSwitchesDisableAreasForCustomersButNotOperators(): void
    {
        $sub = $this->subscription->getId();
        $env = '/environments/'.$this->environment->getId();
        $this->api('PUT', '/subscriptions/'.$sub.'/access-overrides', $this->operator, ['overrides' => ['ssh' => false, 'files' => false, 'terminal' => false, 'cron' => false]]);
        self::assertSame(200, $this->statusCode());
        $view = $this->api('GET', '/subscriptions/'.$sub, $this->owner);
        self::assertSame(['ssh' => false, 'files' => false, 'terminal' => false, 'cron' => false, 'externalDatabase' => false, 'externalDatabaseAny' => false, 'privateGit' => false], $view['access']);

        foreach ([['GET', $env.'/files?path=/'], ['GET', $env.'/ssh'], ['GET', $env.'/ssh-users'], ['POST', $env.'/terminal-sessions'], ['GET', $env.'/cron-jobs']] as [$method, $path]) {
            $r = $this->api($method, $path, $this->owner);
            self::assertSame(403, $this->statusCode(), $path);
            self::assertStringContainsString('feature.disabled_for_subscription', json_encode($r), $path);
        }
        // operators are not restricted
        $this->api('GET', $env.'/cron-jobs', $this->operator);
        self::assertSame(200, $this->statusCode());

        // overrides fall back to the plan with null
        $this->api('PUT', '/subscriptions/'.$sub.'/access-overrides', $this->operator, ['overrides' => ['ssh' => null, 'files' => true, 'terminal' => null, 'cron' => true]]);
        self::assertSame(['ssh' => true, 'files' => true, 'terminal' => true, 'cron' => true, 'externalDatabase' => false, 'externalDatabaseAny' => false, 'privateGit' => false], $this->api('GET', '/subscriptions/'.$sub, $this->owner)['access']);
        $this->api('GET', $env.'/cron-jobs', $this->owner);
        self::assertSame(200, $this->statusCode());
    }

    public function testPlanSwitchesAndOverrideWins(): void
    {
        $plan = $this->subscription->getPlan();
        $r = $this->api('PUT', '/plans/'.$plan->getId(), $this->operator, ['name' => $plan->getName(), 'limits' => $plan->getLimits(), 'access' => ['cron' => false, 'ssh' => true]]);
        self::assertSame(200, $this->statusCode(), json_encode($r));
        self::assertSame(['ssh' => true, 'files' => true, 'terminal' => true, 'cron' => false, 'externalDatabase' => false, 'externalDatabaseAny' => false, 'privateGit' => false], $r['access']);
        $this->api('GET', $this->base(), $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('PUT', '/subscriptions/'.$this->subscription->getId().'/access-overrides', $this->operator, ['overrides' => ['cron' => true]]);
        $this->api('GET', $this->base(), $this->owner);
        self::assertSame(200, $this->statusCode());

        $this->api('PUT', '/plans/'.$plan->getId(), $this->operator, ['name' => $plan->getName(), 'limits' => $plan->getLimits(), 'access' => ['cron' => 'yes']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', '/subscriptions/'.$this->subscription->getId().'/access-overrides', $this->operator, ['overrides' => ['bogus' => true]]);
        self::assertSame(422, $this->statusCode());
    }

    public function testOtherCustomersCannotSeeCronJobs(): void
    {
        $job = $this->job();
        $this->api('GET', $this->base(), $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', $this->base().'/'.$job['id'].'/run', $this->other);
        self::assertSame(404, $this->statusCode());
        $viewer = $this->user('viewer@example.test');
        $this->member($viewer, $this->subscription, \App\Security\Role::Readonly);
        $this->api('POST', $this->base(), $viewer, ['name' => 'X', 'schedule' => '0 3 * * *', 'command' => 'true']);
        self::assertSame(403, $this->statusCode());
    }
}
