<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** `GET /system/topology`: operators only, nodes and edges per contract, filters, depth, truncation. */
final class TopologyTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
    }

    /** @param list<array<string, mixed>> $nodes @return array<string, array<string, mixed>> */
    private function byType(array $nodes): array
    {
        $by = [];
        foreach ($nodes as $node) {
            $by[$node['type']][] = $node;
        }

        return $by;
    }

    public function testTheGraphHasNodesEdgesAndHonestStatus(): void
    {
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        $web = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);

        $graph = $this->api('GET', '/system/topology?depth=6', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertFalse($graph['truncated']);
        self::assertNotEmpty($graph['generatedAt']);
        $types = $this->byType($graph['nodes']);
        self::assertEqualsCanonicalizing(['server', 'customer', 'subscription', 'project', 'environment', 'service', 'database', 'domain'], array_keys($types));
        self::assertSame(['local', 'ok'], [$types['server'][0]['label'], $types['server'][0]['status']]);
        self::assertSame($this->environment->getId(), $types['environment'][0]['id']);
        self::assertSame($this->environment->projectId(), $types['environment'][0]['parentId']);
        self::assertSame(['web', $this->environment->getId(), '/services/'.$web['resource']['id']], [$types['service'][0]['label'], $types['service'][0]['parentId'], $types['service'][0]['link']]);
        self::assertSame('unknown', $types['service'][0]['status'], 'no fresh health probe: unknown, not ok');
        self::assertSame($db['resource']['id'], $types['database'][0]['id']);

        $edges = array_column($graph['edges'], null, 'id');
        $kinds = array_count_values(array_column($graph['edges'], 'kind'));
        self::assertGreaterThanOrEqual(6, $kinds['contains']);
        self::assertSame(1, $kinds['routes_to']);
        self::assertSame(1, $kinds['uses']);
        self::assertArrayHasKey("uses:{$web['resource']['id']}:{$db['resource']['id']}", $edges);
        $ids = array_column($graph['nodes'], 'id');
        foreach ($graph['edges'] as $edge) {
            self::assertContains($edge['from'], $ids);
            self::assertContains($edge['to'], $ids);
        }
        foreach ($graph['nodes'] as $node) {
            self::assertTrue($node['parentId'] === null || in_array($node['parentId'], $ids, true), 'every parent is part of the graph');
            self::assertContains($node['status'], ['ok', 'warning', 'critical', 'unknown']);
        }
        self::assertStringNotContainsString('pw-1', json_encode($graph), 'ids, names and numbers only');
    }

    public function testAFreshHealthyProbeMakesAServiceOkAndAFailureCritical(): void
    {
        $web = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->api('GET', "/services/{$web['resource']['id']}/health", $this->owner);
        $status = fn () => array_column(array_filter($this->api('GET', '/system/topology?depth=6', $this->operator)['nodes'], static fn ($n) => $n['type'] === 'service'), 'status')[0];
        self::assertSame('ok', $status());

        $this->nexusd->services[$this->environment->cellId()]['s-'.strtolower($web['resource']['id'])]['health'] = 'unhealthy';
        $this->api('GET', "/services/{$web['resource']['id']}/health", $this->owner);
        self::assertSame('critical', $status());
        $project = array_values(array_filter($this->api('GET', '/system/topology?depth=6', $this->operator)['nodes'], static fn ($n) => $n['type'] === 'project'))[0];
        self::assertSame('critical', $project['status'], 'a container shows the worst state of what it holds');
    }

    public function testFiltersAndDepthLimitTheGraph(): void
    {
        $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $other = $this->environment($this->customer('Other'), 'other');

        $shallow = $this->byType($this->api('GET', '/system/topology?depth=1', $this->operator)['nodes']);
        self::assertArrayNotHasKey('environment', $shallow);
        self::assertArrayHasKey('subscription', $shallow);
        $mine = $this->api('GET', "/system/topology?depth=6&customerId={$this->environment->getSubscription()->getCustomer()->getId()}", $this->operator);
        self::assertSame(['Demo'], array_column($this->byType($mine['nodes'])['customer'], 'label'));
        self::assertNotContains($other->getId(), array_column($mine['nodes'], 'id'));
        self::assertSame(['local'], array_column($this->byType($mine['nodes'])['server'], 'label'), 'the server hosting the project is part of its picture');

        $server = $this->api('GET', "/system/topology?depth=6&nodeId={$this->local->getId()}", $this->operator);
        self::assertContains($other->getId(), array_column($server['nodes'], 'id'));
        $this->api('GET', '/system/topology?depth=9', $this->operator);
        self::assertSame(422, $this->statusCode());
    }

    public function testOnlyOperatorsSeeTheTopology(): void
    {
        $this->api('GET', '/system/topology', $this->owner);
        $this->assertProblem(403, 'auth.forbidden');
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->environment->getSubscription(), \App\Security\Role::Developer);
        $this->api('GET', '/system/topology', $dev);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/system/topology');
        self::assertSame(401, $this->statusCode());
    }
}
