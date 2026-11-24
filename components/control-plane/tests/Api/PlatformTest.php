<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Service;
use App\Reconcile\Reconciler;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** Overview, search, jobs, audit, health monitoring and the Phase 3 placeholders. */
final class PlatformTest extends ApiTestCase
{
    public function testOverviewDependsOnTheRole(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Demo', $owner), 'demo');
        $this->api('POST', "/environments/{$environment->getId()}/services", $owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);

        $platform = $this->api('GET', '/overview', $operator);
        self::assertSame('operator', $platform['audience']);
        self::assertEquals(['customers' => 1, 'subscriptions' => 1, 'projects' => 1, 'services' => 1, 'domains' => 1, 'nodes' => 1, 'nodesOffline' => 0], array_intersect_key($platform['counts'], array_flip(['customers', 'subscriptions', 'projects', 'services', 'domains', 'nodes', 'nodesOffline'])));
        self::assertArrayHasKey('updates', $platform);
        self::assertArrayNotHasKey('subscriptions', $platform);
        self::assertNotEmpty($platform['recentJobs']);

        $member = $this->api('GET', '/overview', $owner);
        self::assertSame('member', $member['audience']);
        self::assertArrayNotHasKey('customers', $member['counts']);
        self::assertArrayNotHasKey('updates', $member);
        self::assertSame(['demo', 'active', 'healthy', 1], [$member['subscriptions'][0]['name'], $member['subscriptions'][0]['status'], $member['subscriptions'][0]['health'], $member['subscriptions'][0]['servicesTotal']]);
        self::assertSame(1, $member['counts']['subscriptions']);
    }

    public function testSearchFindsOnlyWhatTheUserMaySee(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $other = $this->user('other@example.test');
        $this->subscription($this->customer('Bäckerei Shop', $owner), 'shop');
        $this->subscription($this->customer('Fremd Shop', $other), 'fremdshop');

        $hits = $this->items('/search?q=shop', $owner);
        self::assertSame([['subscription', 'shop']], array_map(static fn ($h) => [$h['type'], $h['title']], $hits));
        self::assertStringStartsWith('/subscriptions/', $hits[0]['link']);
        $all = array_column($this->items('/search?q=shop', $operator), 'type');
        self::assertEqualsCanonicalizing(['customer', 'customer', 'subscription', 'subscription'], $all);
        self::assertSame(['subscription'], array_unique(array_column($this->items('/search?q=shop&types=subscription', $operator), 'type')));

        $this->api('GET', '/search?q=s', $owner);
        self::assertSame(422, $this->statusCode());
        $this->api('GET', '/search', $owner);
        self::assertSame(422, $this->statusCode());
    }

    public function testJobsAreVisibleToTheirCustomerOnly(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $mine = $this->user('mine@example.test');
        $theirs = $this->user('theirs@example.test');
        $environment = $this->environment($this->customer('Mine', $mine), 'mine');
        $subscription = $environment->getSubscription();
        $foreignEnvironment = $this->environment($this->customer('Theirs', $theirs), 'theirs');
        $foreign = $foreignEnvironment->getSubscription();
        $job = $this->api('POST', "/environments/{$environment->getId()}/backups", $mine);
        $foreignJob = $this->api('POST', "/environments/{$foreignEnvironment->getId()}/backups", $theirs);
        self::assertSame([$environment->projectId()], [$job['projectId']]);
        self::assertSame([$job['id']], array_column($this->items("/jobs?subscriptionId={$subscription->getId()}", $mine), 'id'));

        self::assertSame([$job['id']], array_column($this->items('/jobs', $mine), 'id'));
        $this->api('GET', '/jobs/'.$foreignJob['id'], $mine);
        $this->assertProblem(404, 'job.not_found');
        self::assertCount(2, $this->items('/jobs?type=backup.*', $operator));
        self::assertCount(0, $this->items('/jobs?type=service.*', $operator));
        self::assertSame([$foreignJob['id']], array_column($this->items("/jobs?subscriptionId={$foreign->getId()}&status=succeeded", $operator), 'id'));

        $audit = $this->items('/system/audit?action=backup.*', $operator);
        self::assertCount(2, $audit);
        self::assertSame($mine->getId(), $this->items("/system/audit?subscriptionId={$subscription->getId()}", $operator)[0]['actor']['id']);
        self::assertSame([], $this->items('/system/audit?actorId=nobody', $operator));
        $this->api('GET', '/system/audit?from=yesterday-ish', $operator);
        self::assertSame(422, $this->statusCode());
    }

    public function testServiceHealthEventsAfterThreeFailedProbes(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Demo', $owner), 'demo');
        $job = $this->api('POST', "/environments/{$environment->getId()}/services", $owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $workload = 's-'.strtolower($job['resource']['id']);
        $reconciler = static::getContainer()->get(Reconciler::class);
        $keys = fn () => array_column($this->items('/notifications', $owner), 'key');

        $this->nexusd->services[$environment->cellId()][$workload]['health'] = 'unhealthy';
        $reconciler->run();
        $reconciler->run();
        self::assertNotContains('service.health_failed', $keys());
        $reconciler->run();
        self::assertContains('service.health_failed', $keys());
        $reconciler->run();
        self::assertCount(1, array_filter($keys(), static fn ($k) => $k === 'service.health_failed'), 'reported once');
        self::assertSame('unhealthy', $this->api('GET', '/services/'.$job['resource']['id'].'/health', $owner)['status']);

        $this->nexusd->services[$environment->cellId()][$workload]['health'] = 'healthy';
        $reconciler->run();
        self::assertSame('healthy', $this->api('GET', '/services/'.$job['resource']['id'], $owner)['health']['status']);
        self::assertSame(0, $this->em->find(Service::class, $job['resource']['id'])->getHealthFailures());
    }

    public function testPhaseThreeOperationsAnswer501AfterTheCapabilityCheck(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        $readonly = $this->user('ro@example.test');
        $this->member($readonly, $subscription, Role::Readonly);

        foreach ([['GET', '/system/ai/providers'], ['GET', '/automations'], ['GET', '/approvals'], ['POST', "/subscriptions/{$subscription->getId()}/ai/keys"], ['POST', '/assistant/ask']] as [$method, $path]) {
            $this->api($method, $path, $operator);
            $this->assertProblem(501, 'feature.not_available', $path);
        }
        $this->api('GET', '/system/ai/providers', $owner);
        self::assertSame(403, $this->statusCode()); // the capability is enforced even though the feature is not there yet
        $this->api('POST', "/subscriptions/{$subscription->getId()}/ai/keys", $readonly);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/hooks/sometoken', null, ['a' => 1]);
        $this->assertProblem(501, 'feature.not_available');
        $this->api('POST', '/ai/v1/chat/completions');
        self::assertSame(501, $this->statusCode());
        self::assertSame('feature_not_available', json_decode($this->client->getResponse()->getContent(), true)['error']['code']);
    }

    public function testSecurityAndPlatformAreasAreRoutedAndAnswer501(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);

        foreach ([['GET', '/branding'], ['POST', '/signup'], ['GET', '/signup/plans'], ['POST', '/billing/webhooks/stripe'], ['POST', '/signup/verify']] as [$method, $path]) {
            $this->api($method, $path);
            $this->assertProblem(501, 'feature.not_available', "public {$method} {$path}");
        }
        foreach ([['GET', '/system/settings'], ['GET', '/system/software'], ['PUT', '/system/billing'], ['GET', '/system/audit/verify'], ['GET', '/system/policy-exceptions']] as [$method, $path]) {
            $this->api($method, $path, $owner);
            self::assertSame(403, $this->statusCode(), "owner {$method} {$path}: capability first");
        }
        foreach ([['GET', '/system/software'], ['GET', '/security/threat-map'], ['GET', "/customers/{$customer->getId()}/billing"], ['GET', '/waf/events'], ['GET', '/bulk/operations']] as [$method, $path]) {
            $this->api($method, $path, $method === 'GET' && str_starts_with($path, '/system') ? $operator : $owner);
            $this->assertProblem(501, 'feature.not_available', "{$method} {$path}");
        }
        $this->api('GET', '/system/billing', $owner);
        $this->assertProblem(501, 'feature.not_available'); // customers hold billing.read
        $this->api('POST', '/system/billing/reconcile', $owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testCustomerNotesAreOperatorOnly(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $path = '/customers/'.$customer->getId();

        $this->api('PATCH', $path, $operator, ['notes' => 'zahlt spät', 'name' => 'Demo GmbH']);
        self::assertSame('zahlt spät', $this->api('GET', $path, $operator)['notes']);
        $seen = $this->api('GET', $path, $owner);
        self::assertNull($seen['notes']);
        self::assertSame('Demo GmbH', $seen['name']);
        $this->api('PATCH', $path, $owner, ['notes' => 'x']);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', $path, $owner, ['name' => 'Demo AG', 'locale' => 'en']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('en', $this->api('GET', $path, $owner)['locale']);
        self::assertCount(1, $this->items('/customers', $owner));
        $this->api('PATCH', $path, $owner, ['locale' => 'xx']);
        self::assertSame(422, $this->statusCode());
    }
}
