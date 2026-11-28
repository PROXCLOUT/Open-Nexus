<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\OperatorRole;
use App\Entity\Service;
use App\Entity\User;
use App\Metrics\MetricSampler;
use App\Metrics\MetricStore;
use App\Node\NodeMonitor;
use App\Tests\ApiTestCase;

/** Operator monitoring (`GET /metrics/monitoring`): aggregation over the hierarchy on fake per-cell metrics, deletion shown separately, authorization. */
final class MonitoringTest extends ApiTestCase
{
    private const MB = 1048576;

    private User $operator;
    private User $owner;
    private Customer $acme;
    private Customer $beta;
    private Environment $acmeProd;
    private Environment $acmeSecond;
    private Environment $acmeGone;
    private Environment $betaProd;
    private Service $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->acme = $this->customer('Acme', $this->owner);
        $this->beta = $this->customer('Beta');
        $subscription = $this->subscription($this->acme, 'acme-sub');
        $this->acmeProd = $this->production($this->project($subscription, 'acme-a'));
        $this->acmeSecond = $this->production($this->project($subscription, 'acme-b'));
        $this->acmeGone = $this->production($this->project($subscription, 'acme-gone'));
        $this->betaProd = $this->environment($this->beta, 'beta');
        $this->web = new Service($this->managed($this->acmeProd), 'web', 'website', ['runtime' => 'php', 'source' => null, 'documentRoot' => '.']);
        $this->em->persist($this->web);
        $this->em->flush();
        static::getContainer()->get(NodeMonitor::class)->poll(); // the node reports cores and memory
    }

    private function sample(): int
    {
        $sampler = static::getContainer()->get(MetricSampler::class);
        $now = time();
        $sampler->run($now - 60);
        $sampler->run($now - 30);
        $sampler->run($now);

        return $now;
    }

    private function gone(): void
    {
        $project = $this->managed($this->acmeGone)->getProject();
        $project->markDeleted(new \DateTimeImmutable('+30 days'));
        $this->managed($this->acmeGone)->markDeleted(new \DateTimeImmutable('+30 days'));
        $this->em->flush();
    }

    /** @param list<array<string, mixed>> $rows @return array<string, mixed> */
    private function byLabel(array $rows, string $label): array
    {
        foreach ($rows as $r) {
            if ($r['label'] === $label) {
                return $r;
            }
        }
        self::fail("no row {$label}");
    }

    public function testCustomersAreTheSumOfTheirLiveEnvironmentsAndDeletedOnesAreSeparate(): void
    {
        $this->sample();
        $this->gone();
        $res = $this->api('GET', '/metrics/monitoring?level=customer&range=1h', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['customer', null], [$res['level'], $res['parent']]);

        $acme = $this->byLabel($res['items'], 'Acme');
        $beta = $this->byLabel($res['items'], 'Beta');
        // fake cell: 200 MB, 1 GiB disk, 50 % CPU each; Acme has 2 live environments and 1 in deletion
        self::assertEqualsWithDelta(400 * self::MB, $acme['metrics']['memory']['current'], 1);
        self::assertEqualsWithDelta(200 * self::MB, $beta['metrics']['memory']['current'], 1);
        self::assertEqualsWithDelta(100.0, $acme['metrics']['cpu']['current'], 0.01);
        self::assertEqualsWithDelta(2 * 1073741824, $acme['metrics']['disk']['current'], 1);
        self::assertSame([2, 1], [$acme['environments'], $acme['pendingEnvironments']]);
        self::assertFalse($acme['pendingDeletion']);
        self::assertSame([], $res['pendingItems'], 'a customer with live environments is not a deleted row');

        // the share of the whole server: fake node has 64 GB RAM and 16 cores
        self::assertEqualsWithDelta(round(400 * self::MB / (64 * 1073741824) * 100, 1), $acme['metrics']['memory']['pctOfServer'], 0.1);
        self::assertEqualsWithDelta(round(100.0 / 1600 * 100, 1), $acme['metrics']['cpu']['pctOfServer'], 0.1);
        self::assertEqualsWithDelta(600 * self::MB, $res['totals']['memory'], 1, 'totals count live rows only');
        self::assertSame(1, $res['server']['nodes']);
        self::assertEqualsWithDelta(8 * 1073741824, $res['server']['metrics']['memory']['current'], 1);
        self::assertNotEmpty($acme['metrics']['cpu']['sparkline']);
        self::assertLessThanOrEqual(30, count($acme['metrics']['cpu']['sparkline']));
        self::assertNull($acme['metrics']['requests'], 'no edge measurement: nothing invented');
        self::assertSame(['Acme', 'Beta'], array_column($res['items'], 'label'), 'largest CPU first');
    }

    public function testProjectsAndEnvironmentsListDeletedOnesOnTheirOwn(): void
    {
        $this->sample();
        $this->gone();
        $res = $this->api('GET', "/metrics/monitoring?level=project&parentId={$this->acmeProd->getProject()->getSubscription()->getId()}&range=1h", $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame('acme-sub', $res['parent']['label']);
        self::assertEqualsCanonicalizing(['acme-a', 'acme-b'], array_column($res['items'], 'label'));
        self::assertSame(['acme-gone'], array_column($res['pendingItems'], 'label'));
        self::assertTrue($res['pendingItems'][0]['pendingDeletion']);
        self::assertEqualsWithDelta(200 * self::MB, $res['pendingItems'][0]['metrics']['memory']['current'], 1, 'its data is still measured, but listed apart');
        self::assertEqualsWithDelta(400 * self::MB, $res['totals']['memory'], 1);

        $env = $this->api('GET', "/metrics/monitoring?level=environment&parentId={$this->acmeProd->getProject()->getId()}", $this->operator);
        self::assertSame(['Acme', 'acme-sub', 'acme-a'], $env['items'][0]['context']);
        self::assertSame('production', $env['items'][0]['label']);
    }

    public function testServicesAndTopAndSort(): void
    {
        $now = $this->sample();
        $this->em->clear();
        static::getContainer()->get(MetricStore::class)->write([
            ['scope' => 'service', 'target' => $this->web->getId(), 'metric' => 'cpu', 'ts' => intdiv($now, 15) * 15, 'value' => 33.0],
            ['scope' => 'service', 'target' => $this->web->getId(), 'metric' => 'memory', 'ts' => intdiv($now, 15) * 15, 'value' => 77.0 * self::MB],
        ]);
        $res = $this->api('GET', "/metrics/monitoring?level=service&parentId={$this->acmeProd->getId()}&range=1h", $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertCount(1, $res['items']);
        $row = $res['items'][0];
        self::assertSame(['web', false], [$row['label'], $row['drillable']]);
        self::assertEquals(33.0, $row['metrics']['cpu']['current']);
        self::assertNull($row['metrics']['disk'], 'disk and network are per cell, not per service');

        $top = $this->api('GET', '/metrics/monitoring?level=customer&sort=memory&top=1', $this->operator);
        self::assertCount(1, $top['items']);
        self::assertSame('Acme', $top['items'][0]['label'], 'sorted by memory, descending (2 environments)');
        self::assertTrue($top['truncated']);
    }

    public function testValidation(): void
    {
        $this->api('GET', '/metrics/monitoring?level=planet', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/metrics/monitoring?level=customer&parentId=x', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/metrics/monitoring?sort=colour', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/metrics/monitoring?top=0', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/metrics/monitoring?range=2h', $this->operator);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/metrics/monitoring?level=subscription&parentId=01H0000000000000000000NONE', $this->operator);
        self::assertSame(404, $this->statusCode(), 'an unknown parent');
    }

    public function testCustomersAndOperatorsWithoutTheCapabilityAreRefused(): void
    {
        $this->api('GET', '/metrics/monitoring', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/metrics/monitoring', null);
        self::assertSame(401, $this->statusCode());

        $limited = $this->user('limited@example.test', operator: true);
        $role = new OperatorRole('Ohne Monitoring', null, ['system.read']);
        $this->em->persist($role);
        foreach ($this->managed($limited)->getMemberships() as $m) {
            $m->setOperatorRole('custom', $role);
        }
        $this->em->flush();
        $this->api('GET', '/metrics/monitoring', $limited);
        self::assertSame(403, $this->statusCode());

        $reader = $this->user('reader@example.test', operator: true, operatorRole: 'readonly');
        $this->api('GET', '/metrics/monitoring', $reader);
        self::assertSame(200, $this->statusCode(), 'read-only operators keep every .read capability');
    }
}
