<?php

declare(strict_types=1);

namespace App\Tests\Situation;

use App\Situation\Anomalies;
use App\Situation\LiveBatcher;
use App\Situation\Signal;
use PHPUnit\Framework\TestCase;

final class LiveBatcherTest extends TestCase
{
    private function signal(int $ts, string $rule = '942100', string $country = 'DE', string $id = ''): Signal
    {
        return new Signal(sprintf('%010d-%s', $ts, $id ?: bin2hex(random_bytes(3))), $ts, 'waf', 'blocked', 'warning', '198.51.100.7', $country, 64500, 'X', 'domain', 'd1', 'www.example', 'n1', $rule, 'waf.rule.'.$rule.'.title', '/domains/d1');
    }

    public function testEqualEventsWithinFiveSecondsBecomeOneSummaryWithACount(): void
    {
        $b = new LiveBatcher(10, true);
        $out = $b->batch([$this->signal(1000), $this->signal(1001), $this->signal(1002), $this->signal(1004)]);
        self::assertSame(['waf.blocked', 'summary'], array_column($out, 'event'));
        self::assertSame(3, $out[1]['data']['count']);
        self::assertSame('security.live.summary', $out[1]['data']['messageKey']);
        $later = $b->batch([$this->signal(1010)]);
        self::assertSame(['waf.blocked'], array_column($later, 'event'), 'after the window the rule is announced again');
    }

    public function testAConnectionNeverGetsMoreThanTheLimitPerSecond(): void
    {
        $b = new LiveBatcher(3, true);
        $signals = [];
        for ($i = 0; $i < 20; ++$i) {
            $signals[] = $this->signal(2000, (string) (942000 + $i));
        }
        $out = $b->batch($signals);
        self::assertSame(3, count(array_filter($out, static fn (array $e) => $e['event'] === 'waf.blocked')));
        self::assertSame(17, array_sum(array_map(static fn (array $e) => $e['data']['count'] ?? 0, $out)), 'the rest is counted, not queued');
    }

    public function testCustomersGetNoAddress(): void
    {
        $out = (new LiveBatcher(10, false))->batch([$this->signal(3000)]);
        self::assertArrayNotHasKey('ip', $out[0]['data']['origin']);
        $op = (new LiveBatcher(10, true))->batch([$this->signal(3000)]);
        self::assertSame('198.51.100.7', $op[0]['data']['origin']['ip']);
    }

    public function testSeverityOrderAndMedian(): void
    {
        self::assertTrue(LiveBatcher::atLeast('critical', 'warning'));
        self::assertFalse(LiveBatcher::atLeast('info', 'warning'));
        self::assertSame(2.5, Anomalies::median([4, 1, 2, 3]));
        self::assertSame(3.0, Anomalies::median([5, 3, 1]));
        self::assertSame(0.0, Anomalies::median([]));
    }
}
