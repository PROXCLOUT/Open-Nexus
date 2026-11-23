<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Metrics\Lttb;
use App\Metrics\MetricCatalog;
use App\Metrics\MetricSampler;
use App\Metrics\MetricStore;
use App\Node\NodeMonitor;
use App\Tests\ApiTestCase;
use Doctrine\DBAL\Connection;

/** Metrics (contracts/metrics.md): sampling with rates, series with LTTB and gaps, summary, scope-dependent access, live stream. */
final class MetricsTest extends ApiTestCase
{
    private const T0 = 1_800_000_000;

    private User $operator;
    private User $owner;
    private User $other;
    private Environment $environment;
    private Environment $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        $this->foreign = $this->environment($this->customer('Fremd', $this->other), 'fremd');
        static::getContainer()->get(NodeMonitor::class)->poll(); // the node reports cores and memory
    }

    private function sampler(): MetricSampler
    {
        return static::getContainer()->get(MetricSampler::class);
    }

    private function store(): MetricStore
    {
        return static::getContainer()->get(MetricStore::class);
    }

    /** Three samples 30 s apart: the first only primes the counters */
    private function sampleThree(): int
    {
        $now = time();
        $this->sampler()->run($now - 60);
        $this->sampler()->run($now - 30);
        $this->sampler()->run($now);

        return $now;
    }

    public function testCountersBecomeRates(): void
    {
        $this->sampleThree();
        $series = $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=cpu,memory,net_in&range=1h", $this->owner);

        self::assertSame(200, $this->statusCode());
        $by = array_column($series['series'], null, 'metric');
        self::assertSame('percent', $by['cpu']['unit']);
        self::assertCount(2, $by['cpu']['points'], 'the first sample has no rate');
        self::assertEqualsWithDelta(50.0, $by['cpu']['points'][0][1], 0.01, '15 CPU seconds in 30 s = 50 %');
        self::assertEqualsWithDelta(100.0, $by['net_in']['points'][0][1], 0.01, '3000 bytes in 30 s');
        self::assertEqualsWithDelta(200 * 1048576, $by['memory']['summary']['current'], 1);
        self::assertEquals(100, $by['cpu']['limit'], 'the cell limit (1 CPU) is the limit line');
        self::assertEquals(1024 * 1048576, $by['memory']['limit']);
        self::assertGreaterThanOrEqual(15, $series['stepSeconds']);
        self::assertFalse($series['truncated']);
    }

    public function testACounterThatGoesBackwardsIsAGapNotANegativeValue(): void
    {
        $now = time();
        $this->sampler()->run($now - 90);
        $this->sampler()->run($now - 60);
        $this->nexusd->samples = 0; // restarted cell: counters start again
        $this->sampler()->run($now - 30);
        $this->sampler()->run($now);

        $series = $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=cpu&range=1h", $this->owner)['series'][0];
        $values = array_column($series['points'], 1);
        self::assertSame([], array_filter($values, static fn ($v) => $v !== null && $v < 0));
    }

    public function testParentsAreTheSumOfTheirEnvironments(): void
    {
        $this->sampleThree();
        $subscription = $this->environment->getProject()->getSubscription()->getId();
        $summary = $this->api('GET', "/metrics/summary?scope=subscription&id={$subscription}&metrics=memory,cpu&range=1h", $this->owner);

        self::assertSame(200, $this->statusCode());
        $items = array_column($summary['items'], null, 'metric');
        self::assertEqualsWithDelta(200 * 1048576, $items['memory']['current'], 1);
        self::assertNull($items['memory']['previous'], 'no data in the period before');
        self::assertNull($items['memory']['changePct']);
        self::assertLessThanOrEqual(30, count($items['cpu']['sparkline']));
        self::assertEquals(100, $this->api('GET', "/metrics/series?scope=subscription&id={$subscription}&metrics=cpu&range=1h", $this->owner)['series'][0]['limit'], 'subscription ceiling: 1 CPU');
    }

    public function testTheSummaryComparesWithThePreviousPeriod(): void
    {
        $now = time();
        $this->store()->write([
            ['scope' => 'environment', 'target' => $this->environment->getId(), 'metric' => 'memory', 'ts' => $now - 4000, 'value' => 100.0],
            ['scope' => 'environment', 'target' => $this->environment->getId(), 'metric' => 'memory', 'ts' => $now - 60, 'value' => 150.0],
        ]);
        $item = $this->api('GET', "/metrics/summary?scope=environment&id={$this->environment->getId()}&metrics=memory&range=1h", $this->owner)['items'][0];

        self::assertEquals([150, 100, 50], [$item['current'], $item['previous'], $item['changePct']]);
    }

    public function testNodeMetricsAreForOperatorsOnly(): void
    {
        $this->sampleThree();
        $node = $this->local->getId();
        $ok = $this->api('GET', "/metrics/series?scope=node&id={$node}&metrics=cpu,memory,disk&range=1h", $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertEquals(12.5, $ok['series'][0]['summary']['current']);
        self::assertEquals(1600, $ok['series'][0]['limit'], '16 cores');

        $this->api('GET', "/metrics/series?scope=node&id={$node}&metrics=cpu", $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', "/metrics/live?scope=node&ids={$node}", $this->owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testCustomersNeverSeeForeignScopes(): void
    {
        $this->sampleThree();
        foreach ([
            ['environment', $this->foreign->getId()],
            ['project', $this->foreign->getProject()->getId()],
            ['subscription', $this->foreign->getProject()->getSubscription()->getId()],
        ] as [$scope, $id]) {
            $this->api('GET', "/metrics/series?scope={$scope}&id={$id}&metrics=cpu", $this->owner);
            self::assertSame(404, $this->statusCode(), $scope);
            $this->api('GET', "/metrics/summary?scope={$scope}&id={$id}&metrics=cpu", $this->owner);
            self::assertSame(404, $this->statusCode(), $scope);
            $this->api('GET', "/metrics/live?scope={$scope}&ids={$id}", $this->owner);
            self::assertSame(404, $this->statusCode(), $scope);
        }
    }

    public function testUnsupportedAndUnknownMetricsAreRefused(): void
    {
        $node = $this->local->getId();
        $this->api('GET', "/metrics/series?scope=node&id={$node}&metrics=requests", $this->operator);
        $this->assertProblem(422, 'metrics.metric_unsupported');
        $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=cpu,bogus", $this->owner);
        $this->assertProblem(422, 'validation.failed');
        $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=cpu&range=2h", $this->owner);
        $this->assertProblem(422, 'validation.failed');
        // supported, but nobody measures it (no edge): empty, nothing invented
        $series = $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=requests,latency_p95", $this->owner);
        self::assertSame([], $series['series'][0]['points']);
        self::assertNull($series['series'][0]['summary']['current']);
    }

    public function testTheSeriesIsDownsampledOnTheServerButTheSummaryKeepsTheSpike(): void
    {
        $now = time();
        $points = [];
        for ($i = 0; $i < 240; ++$i) {
            $points[] = ['scope' => 'environment', 'target' => $this->environment->getId(), 'metric' => 'memory', 'ts' => $now - 3600 + $i * 15, 'value' => 100.0 + ($i === 120 ? 5000.0 : 0.0)];
        }
        $this->store()->write($points);

        $series = $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=memory&range=1h&maxPoints=100", $this->owner)['series'][0];
        self::assertLessThanOrEqual(100, count($series['points']));
        self::assertGreaterThan(50, count($series['points']));
        self::assertEquals(5100, $series['summary']['max'], 'the summary comes from the undownsampled data');
        self::assertContains(5100, array_column($series['points'], 1), 'LTTB keeps the spike');
        $times = array_column($series['points'], 0);
        $sorted = $times;
        sort($sorted);
        self::assertSame($sorted, $times);

        $this->api('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=memory&maxPoints=5", $this->owner);
        self::assertSame(422, $this->statusCode());
    }

    public function testGapsAreNullPoints(): void
    {
        $now = time();
        $target = $this->environment->getId();
        $this->store()->write(array_map(static fn (int $t) => ['scope' => 'environment', 'target' => $target, 'metric' => 'memory', 'ts' => $t, 'value' => 10.0], [$now - 3000, $now - 2985, $now - 2970, $now - 600, $now - 585, $now - 570]));

        $points = $this->api('GET', "/metrics/series?scope=environment&id={$target}&metrics=memory&range=1h", $this->owner)['series'][0]['points'];
        self::assertCount(7, $points);
        self::assertNull($points[3][1], 'no measurement is a gap, never 0');
        self::assertGreaterThan($points[2][0], $points[3][0]);
        self::assertLessThan($points[4][0], $points[3][0]);
    }

    public function testLongRangesUseTheRolledUpTiersAndRetentionDropsOldData(): void
    {
        $now = self::T0;
        $target = $this->environment->getId();
        $raw = [];
        for ($i = 0; $i < 600; ++$i) { // 2.5 hours of 15 s points
            $raw[] = ['scope' => 'environment', 'target' => $target, 'metric' => 'memory', 'ts' => $now - 9000 + $i * 15, 'value' => (float) ($i % 10)];
        }
        $raw[] = ['scope' => 'environment', 'target' => $target, 'metric' => 'memory', 'ts' => $now - 3 * 86400, 'value' => 1.0]; // past the raw retention
        $this->store()->write($raw);
        $this->store()->maintain($now);

        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        self::assertGreaterThan(20, (int) $db->fetchOne('SELECT COUNT(*) FROM metric_points WHERE tier = 1'));
        self::assertGreaterThanOrEqual(1, (int) $db->fetchOne('SELECT COUNT(*) FROM metric_points WHERE tier = 2'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM metric_points WHERE tier = 0 AND ts < ?', [$now - 172800]), 'raw points live 2 days');
        self::assertSame(MetricCatalog::tierFor($now - 86400, $now), 0);
        self::assertSame(1, MetricCatalog::tierFor($now - 7 * 86400, $now));
        self::assertSame(2, MetricCatalog::tierFor($now - 60 * 86400, $now));

        $five = $this->store()->read('environment', [$target], 'memory', $now - 9000, $now, 1);
        self::assertSame(300, $five[1][0] - $five[0][0]);
        self::assertEqualsWithDelta(4.5, $five[1][1], 0.01, 'mean of the bucket');
    }

    public function testLttbKeepsEndsAndShape(): void
    {
        $points = [];
        for ($i = 0; $i < 1000; ++$i) {
            $points[] = [$i, $i === 500 ? 100.0 : sin($i / 50)];
        }
        $out = Lttb::downsample($points, 60);
        self::assertCount(60, $out);
        self::assertSame($points[0], $out[0]);
        self::assertSame($points[999], $out[59]);
        self::assertContains(100.0, array_column($out, 1));
        self::assertSame($points, Lttb::downsample($points, 5000));
        self::assertCount(2, Lttb::downsample($points, 2));
    }

    public function testNoCustomerContentInMetricTargets(): void
    {
        $this->sampleThree();
        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        foreach ($db->fetchAllAssociative('SELECT DISTINCT scope, target, metric FROM metric_points') as $row) {
            self::assertContains($row['scope'], ['node', 'environment', 'service']);
            self::assertContains($row['metric'], array_keys(MetricCatalog::METRICS));
            self::assertMatchesRegularExpression('/^[0-9A-Za-z]{26}$/', $row['target'], 'ids only: no names, hosts or paths');
        }
    }

    public function testNodesShowCurrentUtilization(): void
    {
        $this->sampleThree();
        $nodes = $this->api('GET', '/system/nodes', $this->operator)['items'];
        self::assertSame(8192, $nodes[0]['memoryUsedMB']);
        self::assertEquals(12.5, $nodes[0]['cpuPercent']);
        self::assertSame(65536, $nodes[0]['memoryTotalMB']);
    }

    public function testLiveStreamSendsSamplesAndEnds(): void
    {
        $this->sampleThree();
        $this->api('GET', "/metrics/live?scope=environment&ids={$this->environment->getId()}&metrics=cpu,memory", $this->owner);
        $response = $this->client->getResponse();
        self::assertSame(200, $this->statusCode());
        self::assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
        $body = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString("event: sample\n", $body);
        self::assertStringContainsString("event: end\n", $body);
        preg_match('/event: sample\ndata: (.+)\n/', $body, $m);
        $sample = json_decode($m[1], true);
        self::assertSame(['environment', $this->environment->getId()], [$sample['scope'], $sample['id']]);
        $values = array_column($sample['values'], null, 'metric');
        self::assertEquals(50, round($values['cpu']['value'], 1));
        self::assertEquals(100, $values['cpu']['limit']);
        self::assertEquals(50, $values['cpu']['pct']);
        self::assertSame('ok', $values['cpu']['status']);
        self::assertEquals(19.5, $values['memory']['pct']);
    }

    public function testLiveStatusFollowsTheThresholds(): void
    {
        $now = time();
        $this->store()->write([['scope' => 'environment', 'target' => $this->environment->getId(), 'metric' => 'cpu', 'ts' => $now, 'value' => 85.0], ['scope' => 'environment', 'target' => $this->environment->getId(), 'metric' => 'memory', 'ts' => $now, 'value' => 1024 * 1048576 * 0.97]]);
        $this->api('GET', "/metrics/live?scope=environment&ids={$this->environment->getId()}&metrics=cpu,memory,disk", $this->owner);
        preg_match('/event: sample\ndata: (.+)\n/', $this->client->getInternalResponse()->getContent(), $m);
        $values = array_column(json_decode($m[1], true)['values'], null, 'metric');
        self::assertSame('warning', $values['cpu']['status'], 'from warnAtPct (80)');
        self::assertSame('critical', $values['memory']['status'], 'from 95 %');
        self::assertSame(['unknown', null], [$values['disk']['status'], $values['disk']['value']], 'no measurement: unknown, never 0');
    }

    public function testOperatorsGetAllNodesWithoutIds(): void
    {
        $this->sampleThree();
        $this->api('GET', '/metrics/live', $this->operator);
        self::assertSame(200, $this->statusCode());
        $body = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('"scope":"node"', $body);
        self::assertStringContainsString($this->local->getId(), $body);
    }

    public function testAtMostThreeStreamsPerUser(): void
    {
        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'owner@example.test']);
        foreach (['a', 'b', 'c'] as $id) {
            $db->insert('metric_live_connections', ['id' => 'conn-'.$id, 'user_id' => $user->getId(), 'touched_at' => time()]);
        }
        $this->api('GET', "/metrics/live?scope=environment&ids={$this->environment->getId()}", $this->owner);
        $this->assertProblem(429, 'metrics.live_limit');
        // somebody else is not affected; dead connections (not touched for a minute) do not count
        $this->api('GET', "/metrics/live?scope=environment&ids={$this->foreign->getId()}", $this->other);
        self::assertSame(200, $this->statusCode());
        $db->update('metric_live_connections', ['touched_at' => time() - 120], ['id' => 'conn-a']);
        $this->api('GET', "/metrics/live?scope=environment&ids={$this->environment->getId()}", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM metric_live_connections WHERE user_id = ?', [$user->getId()]), 'a finished stream releases its slot');
    }

    public function testLiveNeedsValidParametersBeforeTheStreamStarts(): void
    {
        $this->api('GET', "/metrics/live?scope=environment&ids={$this->environment->getId()}&intervalSeconds=1", $this->owner);
        $this->assertProblem(422, 'validation.failed');
        $this->api('GET', '/metrics/live', $this->owner); // a customer without ids: all their subscriptions
        self::assertSame(200, $this->statusCode());
        self::assertStringNotContainsString($this->foreign->getProject()->getSubscription()->getId(), $this->client->getInternalResponse()->getContent());
    }

    public function testMetricsNeedSignIn(): void
    {
        $this->rawApi('GET', "/metrics/series?scope=environment&id={$this->environment->getId()}&metrics=cpu");
        self::assertSame(401, $this->statusCode());
    }
}
