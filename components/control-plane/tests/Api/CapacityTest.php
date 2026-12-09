<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Capacity\Capacity;
use App\Entity\Customer;
use App\Entity\Event;
use App\Entity\PolicyException;
use App\Entity\Project;
use App\Entity\User;
use App\Node\NodeMonitor;
use App\Tests\ApiTestCase;

/** Capacity (contracts/capacity.md): node numbers, preview, refusal and exception, settings, events. */
final class CapacityTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private User $other;
    private Customer $customer;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->customer = $this->customer('Demo', $this->owner);
        $this->project = $this->production($this->project($this->subscription($this->customer, 'demo'), 'demo'))->getProject();
        $this->customer('Fremd', $this->other);
        static::getContainer()->get(NodeMonitor::class)->poll();
    }

    /** @return array<string, array<string, mixed>> */
    private function byResource(array $resources): array
    {
        return array_column($resources, null, 'resource');
    }

    private function settings(array $changes, ?int $version = null): array
    {
        $version ??= $this->api('GET', '/system/settings/capacity', $this->operator)['version'];

        return $this->api('PATCH', '/system/settings/capacity', $this->operator, ['version' => $version, 'changes' => $changes]);
    }

    public function testNodeCapacityFollowsTheFormula(): void
    {
        $capacity = $this->api('GET', "/system/nodes/{$this->local->getId()}/capacity", $this->operator);

        self::assertSame(200, $this->statusCode());
        $by = $this->byResource($capacity['resources']);
        self::assertSame(['cpu', 'memory', 'disk', 'build_cpu', 'build_memory'], array_keys($by));
        // 16 cores × 4 − 1 core reserved
        self::assertEquals([16, 4, 63, 1, 'cores', 'ok'], [$by['cpu']['total'], $by['cpu']['overcommitRatio'], $by['cpu']['allocatable'], $by['cpu']['allocated'], $by['cpu']['unit'], $by['cpu']['status']]);
        // memory is not overcommitted: 64 GB − 10 %
        self::assertEquals([65536, 1, 65536 - 6554, 1024], [$by['memory']['total'], $by['memory']['overcommitRatio'], $by['memory']['allocatable'], $by['memory']['allocated']]);
        self::assertNull($by['memory']['used'], 'no measurement yet: null, not 0');
        self::assertSame(80, $by['memory']['warnAtPct']);

        static::getContainer()->get(\App\Metrics\MetricSampler::class)->run();
        $by = $this->byResource($this->api('GET', "/system/nodes/{$this->local->getId()}/capacity", $this->operator)['resources']);
        self::assertEquals(8192, $by['memory']['used']);
        self::assertEquals(0.13, $by['cpu']['used'], '12.5 % of one core in use (100 = one core)');

        $this->api('GET', "/system/nodes/{$this->local->getId()}/capacity", $this->owner);
        self::assertSame(403, $this->statusCode(), 'operators only');
        $this->api('GET', '/system/nodes/unknown/capacity', $this->operator);
        self::assertSame(404, $this->statusCode());
    }

    public function testThePreviewOfAPlanChangeCountsTheSelectionOnce(): void
    {
        $big = $this->plan('Big', limits: ['cpu' => 4.0, 'memoryMB' => 8192, 'diskGB' => 100]);
        $preview = $this->api('POST', '/capacity/preview?breakdown=true', $this->operator, ['projectId' => $this->project->getId(), 'change' => ['planId' => $big->getId()]]);

        self::assertSame(200, $this->statusCode());
        self::assertFalse($preview['anonymized']);
        self::assertSame($this->local->getId(), $preview['nodeId']);
        $memory = $this->byResource($preview['resources'])['memory'];
        self::assertEquals([1024, 8192, 0, 8192], [$memory['allocatedBefore'], $memory['allocatedAfter'], $memory['others'], $memory['selection']]);
        self::assertEquals(round(8192 / (65536 - 6554) * 100, 1), $memory['pctAfter']);
        self::assertSame('ok', $memory['status']);
        self::assertSame([], $memory['breakdown'], 'nothing else on the node');
    }

    public function testBreakdownListsTheLargestOthers(): void
    {
        $this->project($this->subscription($this->customer('Dritter', $this->user('third@example.test')), 'dritter', $this->plan('Gross', limits: ['memoryMB' => 4096])), 'dritter');
        $preview = $this->api('POST', '/capacity/preview?breakdown=true', $this->operator, ['projectId' => $this->project->getId(), 'change' => ['limits' => ['memoryMB' => 512]]]);

        $memory = $this->byResource($preview['resources'])['memory'];
        self::assertEquals([512, 4096], [$memory['selection'], $memory['others']]);
        self::assertSame('dritter', $memory['breakdown'][0]['name']);
        self::assertEquals(4096, $memory['breakdown'][0]['value']);
    }

    public function testCustomersGetAnonymizedPercentages(): void
    {
        $this->project($this->subscription($this->customer('Dritter', $this->user('third@example.test')), 'dritter'), 'dritter');
        $big = $this->plan('Big', selfService: true, limits: ['memoryMB' => 8192]);
        $preview = $this->api('POST', '/capacity/preview?breakdown=true', $this->owner, ['projectId' => $this->project->getId(), 'change' => ['planId' => $big->getId()]]);

        self::assertSame(200, $this->statusCode());
        self::assertTrue($preview['anonymized']);
        self::assertNull($preview['nodeId']);
        $memory = $this->byResource($preview['resources'])['memory'];
        self::assertSame('percent', $memory['unit']);
        self::assertArrayNotHasKey('breakdown', $memory, 'customers never see the others');
        self::assertEquals(round(8192 / (65536 - 6554) * 100, 1), $memory['selection']);
        self::assertEquals(round((8192 + 1024) / (65536 - 6554) * 100, 1), $memory['allocatedAfter']);
        $json = json_encode($preview);
        self::assertStringNotContainsString('dritter', $json);
        self::assertStringNotContainsString($this->local->getId(), $json);

        $this->api('POST', '/capacity/preview', $this->owner, ['nodeId' => $this->local->getId(), 'change' => []]);
        self::assertSame(403, $this->statusCode(), 'a customer does not name a node');
    }

    public function testThePreviewHonoursTheCapabilityOfTheChange(): void
    {
        $subscription = $this->project->getSubscription();
        // a customer may preview a plan change and a new project, but not set limits of a subscription (operator)
        $this->api('POST', '/capacity/preview', $this->owner, ['subscriptionId' => $subscription->getId(), 'change' => ['limits' => ['memoryMB' => 512]]]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/capacity/preview', $this->owner, ['subscriptionId' => $subscription->getId(), 'change' => []]);
        self::assertSame(200, $this->statusCode());
        // isolation: somebody else's project is invisible
        $this->api('POST', '/capacity/preview', $this->other, ['projectId' => $this->project->getId(), 'change' => ['limits' => ['memoryMB' => 512]]]);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', '/capacity/preview', $this->other, ['subscriptionId' => $subscription->getId(), 'change' => []]);
        self::assertSame(404, $this->statusCode());
        // moving is an operator's decision
        $this->api('POST', '/capacity/preview', $this->owner, ['projectId' => $this->project->getId(), 'change' => ['targetNodeId' => $this->local->getId()]]);
        self::assertSame(403, $this->statusCode());
    }

    public function testPreviewOverTheLimitIsCritical(): void
    {
        $this->settings(['systemReserved' => ['memory' => 65000]]);
        $preview = $this->api('POST', '/capacity/preview', $this->operator, ['projectId' => $this->project->getId(), 'change' => []]);

        $memory = $this->byResource($preview['resources'])['memory'];
        self::assertSame('critical', $memory['status']);
        self::assertLessThan(0, $memory['free']);
        $codes = array_column($memory['warnings'], 'code');
        self::assertContains('capacity.exceeded', $codes);
        self::assertContains('capacity.no_measurements', $codes);
        self::assertArrayHasKey('over', $memory['warnings'][0]['params'], 'operators see the amount');
    }

    public function testAnAllocationBeyondTheCapacityIsRefusedUnlessAnExceptionCoversIt(): void
    {
        $this->settings(['systemReserved' => ['memory' => 65000]]); // 536 MB allocatable, 1024 MB already allocated

        $this->api('POST', "/subscriptions/{$this->project->getSubscription()->getId()}/projects", $this->owner, ['name' => 'Zweites']);
        $this->assertProblem(422, 'capacity.exceeded');
        $params = $this->lastProblem()['params'];
        self::assertSame('memory', $params['resource']);
        self::assertArrayNotHasKey('nodeId', $params, 'customers learn no node');
        self::assertSame(1, $this->em->getRepository(Project::class)->count([]), 'nothing was created');

        $this->api('POST', "/subscriptions/{$this->project->getSubscription()->getId()}/projects", $this->operator, ['name' => 'Zweites']);
        $this->assertProblem(422, 'capacity.exceeded');
        self::assertSame($this->local->getId(), $this->lastProblem()['params']['nodeId']);

        // a reduction is always fine
        $this->api('PATCH', "/projects/{$this->project->getId()}", $this->owner, ['limitOverrides' => ['memoryMB' => 512]]);
        self::assertSame(200, $this->statusCode());

        // a temporary exception of the operator lifts the refusal
        $this->em->persist(new PolicyException(Capacity::EXCEPTION_RULE, 'node', $this->local->getId(), 'Migration in Arbeit, Kapazität kommt', $this->managed($this->operator), 'test', new \DateTimeImmutable('+30 days')));
        $this->em->flush();
        $this->api('POST', "/subscriptions/{$this->project->getSubscription()->getId()}/projects", $this->owner, ['name' => 'Zweites']);
        self::assertSame(202, $this->statusCode());
    }

    // Real host: a project in deletion has stopped cells. CPU/memory are free for new projects, its disk is held until the
    // purge – and the operator learns how much of the overrun that is.
    public function testProjectsInDeletionFreeCpuAndMemoryButStillHoldTheDisk(): void
    {
        $this->settings(['systemReserved' => ['memory' => 65000]]); // 536 MB allocatable, 1024 MB allocated by the project
        $url = "/subscriptions/{$this->project->getSubscription()->getId()}/projects";
        $this->api('POST', $url, $this->operator, ['name' => 'Zweites']);
        $before = $this->lastProblem()['params']['over'];
        $this->project->markDeleted(new \DateTimeImmutable('+7 days'));
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE projects SET status = 'pending_deletion' WHERE id = ?", [$this->project->getId()]);
        $this->em->clear();
        $this->api('POST', $url, $this->operator, ['name' => 'Zweites']);
        $after = 202 === $this->statusCode() ? 0.0 : (float) $this->lastProblem()['params']['over'];
        self::assertEqualsWithDelta($before - 1024, $after, 0.01, 'memory of a project in deletion must not count');

        $this->settings(['systemReserved' => ['memory' => 0, 'disk' => 1000]]);
        $this->api('POST', "/subscriptions/{$this->project->getSubscription()->getId()}/projects", $this->operator, ['name' => 'Drittes']);
        $this->assertProblem(422, 'capacity.exceeded_pending');
        $params = $this->lastProblem()['params'];
        self::assertSame(['disk', 'GB'], [$params['resource'], $params['unit']]);
        self::assertGreaterThan(0, $params['pending']);
    }

    public function testChangingThePlanAndMovingAreChecked(): void
    {
        $huge = $this->plan('Riesig', limits: ['memoryMB' => 70000]);
        $subscription = $this->project->getSubscription();
        $this->api('POST', "/subscriptions/{$subscription->getId()}/change-plan", $this->operator, ['planId' => $huge->getId()]);
        $this->assertProblem(422, 'capacity.exceeded');

        // a node that has not reported its hardware has no known capacity: moving there is only planned
        $other = new \App\Entity\Node('worker-2', ['web'], 'http://fake-2:7701');
        $other->recordBaseline(['ok' => true, 'checks' => []]); // ADR-0029: a worker takes placements only with a green baseline
        $this->em->persist($other);
        $this->em->flush();
        $this->api('POST', "/projects/{$this->project->getId()}/move", $this->operator, ['nodeId' => $other->getId()]);
        self::assertSame(200, $this->statusCode());
    }

    public function testExceptionsOfTheCapacityRuleCanBeCreatedThroughTheApi(): void
    {
        $created = $this->api('POST', '/system/policy-exceptions', $this->operator, [
            'ruleId' => 'capacity.allocatable', 'scope' => ['type' => 'server'], 'reason' => 'Kapazität wird nächste Woche erweitert', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 7), 'confirm' => true,
        ]);
        self::assertSame(202, $this->statusCode(), json_encode($created));
        self::assertSame(1, $this->em->getRepository(PolicyException::class)->count(['ruleId' => 'capacity.allocatable']));
    }

    public function testSettingsAreVersionedValidatedAndNotForCustomers(): void
    {
        $defaults = $this->api('GET', '/system/settings/capacity', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertEquals(['version' => 0, 'overcommit' => ['cpu' => 4, 'memory' => 1, 'disk' => 1], 'warnAtPct' => 80, 'systemReserved' => ['cpu' => null, 'memory' => null, 'disk' => null], 'thresholds' => ['cpu' => ['warnAtPct' => null, 'criticalAtPct' => null], 'memory' => ['warnAtPct' => null, 'criticalAtPct' => null], 'disk' => ['warnAtPct' => null, 'criticalAtPct' => null]]], $defaults);

        $changed = $this->settings(['overcommit' => ['memory' => 2], 'warnAtPct' => 70], 0);
        self::assertSame(200, $this->statusCode());
        self::assertEquals([1, 2, 70], [$changed['version'], $changed['overcommit']['memory'], $changed['warnAtPct']]);
        self::assertEquals(4, $changed['overcommit']['cpu'], 'a merge patch keeps the rest');

        $this->settings(['warnAtPct' => 75], 0);
        $this->assertProblem(409, 'settings.version_conflict');
        $this->settings(['warnAtPct' => 10]);
        $this->assertProblem(422, 'settings.invalid');
        $this->settings(['overcommit' => ['cpu' => 99]]);
        $this->assertProblem(422, 'settings.invalid');
        $this->settings(['bogus' => 1]);
        $this->assertProblem(422, 'settings.invalid');
        $reset = $this->settings(['overcommit' => ['memory' => null], 'warnAtPct' => null]);
        self::assertEquals([1, 80], [$reset['overcommit']['memory'], $reset['warnAtPct']], 'null = default');

        $this->api('GET', '/system/settings/capacity', $this->owner);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', '/system/settings/capacity', $this->owner, ['version' => 0, 'changes' => []]);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/system/settings/nonsense', $this->operator);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/system/settings/vulnerabilities', $this->operator);
        self::assertSame(501, $this->statusCode(), 'other sections come later');
    }

    public function testASettingsChangeNeedsReauthenticationAndIsAudited(): void
    {
        $this->autoReauth = false;
        $this->api('PATCH', '/system/settings/capacity', $this->operator, ['version' => 0, 'changes' => ['warnAtPct' => 70]]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
        $this->settings(['warnAtPct' => 70]);
        self::assertSame(200, $this->statusCode());
        $audit = $this->api('GET', '/system/audit?action=settings.section.changed', $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertNotEmpty($audit['items']);
        self::assertSame('capacity', $audit['items'][0]['metadata']['section'] ?? null);
    }

    public function testWarningsAndCriticalEventsOncePerDay(): void
    {
        $this->settings(['systemReserved' => ['memory' => 65000]]);
        $capacity = static::getContainer()->get(Capacity::class);
        $first = $capacity->notify();
        self::assertGreaterThan(0, $first);
        self::assertSame(0, $capacity->notify(), 'once per node, resource and day');
        $keys = array_map(static fn (Event $e) => $e->getKey(), $this->em->getRepository(Event::class)->findAll());
        self::assertContains('capacity.critical', $keys);
        $event = array_values(array_filter($this->em->getRepository(Event::class)->findAll(), static fn (Event $e) => $e->getKey() === 'capacity.critical'))[0];
        self::assertSame('memory', $event->getParams()['resource']);
    }

    public function testPreviewForANewSubscriptionUsesThePlan(): void
    {
        $self = $this->plan('Selbst', selfService: true, limits: ['memoryMB' => 2048]);
        $preview = $this->api('POST', '/capacity/preview', $this->owner, ['change' => ['planId' => $self->getId()]]);
        self::assertSame(200, $this->statusCode());
        self::assertEquals(round(2048 / (65536 - 6554) * 100, 1), $this->byResource($preview['resources'])['memory']['selection']);
    }
}
