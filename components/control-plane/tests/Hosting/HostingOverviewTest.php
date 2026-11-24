<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

/** Operator overviews `/system/ssh` and `/system/cron`: all logins and jobs across subscriptions, gateway status, last runs, failures; operators only. */
final class HostingOverviewTest extends HostingTestCase
{
    private function base(): string
    {
        return '/environments/'.$this->environment->getId();
    }

    private function key(): string
    {
        return 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).random_bytes(32)).' laptop';
    }

    public function testSshOverviewListsLoginsAcrossSubscriptionsWithGatewayStatus(): void
    {
        $empty = $this->api('GET', '/system/ssh', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($empty));
        self::assertSame(0, $empty['totals']['users']);
        self::assertSame([], $empty['items']);
        self::assertSame(2222, $empty['gateway']['port']);
        self::assertSame('off', $empty['gateway']['ftp']);

        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$this->key()], 'shell' => false]);
        self::assertSame(201, $this->statusCode());

        $list = $this->api('GET', '/system/ssh', $this->operator);
        self::assertSame(1, $list['totals']['users']);
        self::assertSame(1, $list['totals']['enabled']);
        self::assertSame(1, $list['totals']['neverLoggedIn']);
        self::assertSame('deploy', $list['items'][0]['username']);
        self::assertSame($this->environment->getName(), $list['items'][0]['environmentName']);
        self::assertSame('Alpha', $list['items'][0]['customerName']);
        self::assertSame(1, $list['items'][0]['keyCount']);
        self::assertArrayNotHasKey('publicKeys', $list['items'][0]);
        self::assertNotEmpty($list['gateway']['nodes']);
        self::assertTrue($list['gateway']['nodes'][0]['configured']);

        self::assertSame(0, $this->api('GET', '/system/ssh?q=nomatch', $this->operator)['total']);
        $this->api('GET', '/system/ssh', $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testCronOverviewShowsJobsLastRunsAndFailures(): void
    {
        $ok = $this->api('POST', $this->base().'/cron-jobs', $this->owner, ['name' => 'Fine', 'schedule' => '0 3 * * 1', 'command' => 'true']);
        $bad = $this->api('POST', $this->base().'/cron-jobs', $this->owner, ['name' => 'Broken', 'schedule' => '0 4 * * *', 'command' => 'echo boom; exit 3']);
        $this->api('POST', $this->base().'/cron-jobs/'.$bad['id'].'/run', $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $this->base().'/cron-jobs/'.$ok['id'].'/run', $this->owner);

        $all = $this->api('GET', '/system/cron', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($all));
        self::assertSame(['jobs' => 2, 'enabled' => 2, 'failing' => 1, 'neverRun' => 0], $all['totals']);
        self::assertCount(1, $all['recentFailures']);
        self::assertSame('Broken', $all['recentFailures'][0]['jobName']);
        self::assertSame(3, $all['recentFailures'][0]['exitCode']);
        self::assertSame('Alpha', $all['recentFailures'][0]['customerName']);
        self::assertSame(['Broken' => 'failed', 'Fine' => 'success'], array_column($all['items'], 'lastStatus', 'name'));

        $failing = $this->api('GET', '/system/cron?failing=true', $this->operator);
        self::assertSame(1, $failing['total']);
        self::assertSame('Broken', $failing['items'][0]['name']);

        $this->api('GET', '/system/cron', $this->owner);
        self::assertSame(403, $this->statusCode());
    }
}
