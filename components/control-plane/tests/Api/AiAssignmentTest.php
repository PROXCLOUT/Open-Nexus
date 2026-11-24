<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AiKey;

final class AiAssignmentTest extends AiTestCase
{
    public function testAssignmentsAreOperatorOnlyToChangeAndVisibleToTheCustomer(): void
    {
        $owner = $this->user('kunde@example.test');
        $customer = $this->customer('Shop', $owner);
        $sub = $this->subscription($customer, 'shop');
        $stranger = $this->user('fremd@example.test');
        $this->customer('Fremd', $stranger);
        $local = $this->model($this->provider('ollama')['id'], 'llama3');
        $claude = $this->model($this->provider('anthropic')['id'], 'claude-x');

        $a = $this->assign($customer, null, [$local['id'], $claude['id']], ['monthlyTokenQuota' => 1000]);
        self::assertSame(['local', 'external'], array_column($a['models'], 'location'));
        self::assertNull($a['externalDataConsent']);

        $path = "/customers/{$customer->getId()}/ai-assignments";
        $this->api('POST', $path, $this->operator, ['modelIds' => [$local['id']], 'defaultModelId' => $local['id'], 'purposes' => ['assistant']]);
        $this->assertProblem(409, 'ai.assignment_exists');
        $this->api('POST', $path, $this->operator, ['subscriptionId' => $sub->getId(), 'modelIds' => [$local['id']], 'defaultModelId' => $claude['id'], 'purposes' => ['assistant']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', $path, $this->operator, ['subscriptionId' => $sub->getId(), 'modelIds' => ['nope'], 'defaultModelId' => 'nope', 'purposes' => ['assistant']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', $path, $this->operator, ['subscriptionId' => $sub->getId(), 'modelIds' => [$local['id']], 'defaultModelId' => $local['id'], 'purposes' => ['mining']]);
        $this->assertProblem(422, 'validation.failed');

        self::assertCount(1, $this->items($path, $owner));
        $this->api('GET', "{$path}/{$a['id']}", $owner);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $path, $owner, ['modelIds' => [$local['id']], 'defaultModelId' => $local['id'], 'purposes' => ['assistant']]);
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', "{$path}/{$a['id']}", $owner, ['confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', $path, $stranger);
        self::assertSame(404, $this->statusCode());

        $plan = $this->api('DELETE', "{$path}/{$a['id']}", $this->operator);
        self::assertSame(['ai.assignment.delete', true], [$plan['action'], $plan['destructive']]);
        $this->api('DELETE', "{$path}/{$a['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], $this->items($path, $this->operator));
    }

    public function testSubscriptionAssignmentOverridesTheCustomerOne(): void
    {
        $owner = $this->user('kunde@example.test');
        $customer = $this->customer('Shop', $owner);
        $sub = $this->subscription($customer, 'shop');
        $one = $this->model($this->provider('ollama')['id'], 'one');
        $two = $this->model($this->provider('openai-compatible', ['enabled' => true])['id'], 'two');
        $this->assign($customer, null, [$one['id']], ['monthlyTokenQuota' => 500]);
        $own = $this->assign($customer, $sub, [$two['id']], ['monthlyTokenQuota' => 9000]);

        $ai = $this->api('GET', "/subscriptions/{$sub->getId()}/ai", $owner);
        self::assertSame(['subscription', $own['id'], 9000, '/ai/v1'], [$ai['scope'], $ai['assignmentId'], $ai['monthlyTokenQuota'], $ai['gatewayUrl']]);
        self::assertSame([$two['id']], array_column($ai['models'], 'id'));
        self::assertSame(9000, $ai['usage']['quotaRemaining']);
        self::assertTrue($ai['consentRequired']);

        $this->api('DELETE', "/customers/{$customer->getId()}/ai-assignments/{$own['id']}", $this->operator, ['confirm' => true]);
        $ai = $this->api('GET', "/subscriptions/{$sub->getId()}/ai", $owner);
        self::assertSame(['customer', [$one['id']], false], [$ai['scope'], array_column($ai['models'], 'id'), $ai['consentRequired']]);
    }

    public function testNoAssignmentMeansDisabled(): void
    {
        $owner = $this->user('kunde@example.test');
        $sub = $this->subscription($this->customer('Shop', $owner), 'shop');
        $ai = $this->api('GET', "/subscriptions/{$sub->getId()}/ai", $owner);
        self::assertSame([false, [], null, false], [$ai['enabled'], $ai['models'], $ai['scope'], $ai['consentRequired']]);
        $this->api('POST', "/subscriptions/{$sub->getId()}/ai/keys", $owner, ['name' => 'ci']);
        $this->assertProblem(409, 'ai.no_model');
    }

    public function testConsentForExternalProvidersIsExactRecordedOnBehalfAndResetByNewProviders(): void
    {
        $owner = $this->user('kunde@example.test');
        $customer = $this->customer('Shop', $owner);
        $sub = $this->subscription($customer, 'shop');
        $p1 = $this->provider('anthropic');
        $p2 = $this->provider('openai');
        $m1 = $this->model($p1['id'], 'claude-x');
        $m2 = $this->model($p2['id'], 'gpt-x');
        $a = $this->assign($customer, null, [$m1['id']]);

        $this->consent($sub, $owner, $p2['id']);
        $this->assertProblem(422, 'validation.failed');
        $this->consent($sub, $owner);
        $this->assertProblem(422, 'validation.failed');
        $granted = $this->consent($sub, $owner, $p1['id']);
        self::assertSame(200, $this->statusCode());
        self::assertSame([false, [$p1['id']], 'kunde@example.test'], [$granted['onBehalf'], $granted['providerIds'], $granted['acceptedBy']['email']]);
        $ai = $this->api('GET', "/subscriptions/{$sub->getId()}/ai", $owner);
        self::assertFalse($ai['consentRequired']);

        $this->api('PUT', "/customers/{$customer->getId()}/ai-assignments/{$a['id']}", $this->operator, ['modelIds' => [$m1['id'], $m2['id']], 'defaultModelId' => $m1['id'], 'purposes' => ['assistant']]);
        self::assertNull($this->lastProblem()['externalDataConsent'], 'a new external provider needs a new consent');
        self::assertTrue($this->api('GET', "/subscriptions/{$sub->getId()}/ai", $owner)['consentRequired']);

        $onBehalf = $this->consent($sub, $this->operator, $p1['id'], $p2['id']);
        self::assertTrue($onBehalf['onBehalf']);
        $this->api('DELETE', "/subscriptions/{$sub->getId()}/ai/consent", $owner);
        self::assertSame(204, $this->statusCode());
        self::assertTrue($this->api('GET', "/subscriptions/{$sub->getId()}/ai", $owner)['consentRequired']);
        self::assertStringContainsString('ai.consent_granted', $this->auditDump());
    }

    public function testKeysAreShownOnceStoredHashedAndRevokedAfterConfirm(): void
    {
        $owner = $this->user('kunde@example.test');
        $customer = $this->customer('Shop', $owner);
        $sub = $this->subscription($customer, 'shop');
        $model = $this->model($this->provider('ollama')['id'], 'llama3');
        $this->assign($customer, null, [$model['id']], ['purposes' => ['assistant']]);
        $this->api('POST', "/subscriptions/{$sub->getId()}/ai/keys", $owner, ['name' => 'ci']);
        $this->assertProblem(403, 'ai.purpose_not_allowed');
        $this->api('PUT', "/customers/{$customer->getId()}/ai-assignments/{$this->items("/customers/{$customer->getId()}/ai-assignments", $owner)[0]['id']}", $this->operator, ['modelIds' => [$model['id']], 'defaultModelId' => $model['id'], 'purposes' => ['assistant', 'api']]);

        $key = $this->api('POST', "/subscriptions/{$sub->getId()}/ai/keys", $owner, ['name' => 'ci']);
        self::assertSame(201, $this->statusCode());
        self::assertStringStartsWith('nxai_', $key['key']);
        self::assertSame(substr($key['key'], 0, 9), $key['prefix']);
        self::assertSame($key['id'], $this->em->getRepository(AiKey::class)->findOneBy(['keyHash' => hash('sha256', $key['key'])])?->getId());
        $listed = $this->items("/subscriptions/{$sub->getId()}/ai/keys", $owner);
        self::assertStringNotContainsString($key['key'], json_encode($listed));
        self::assertSame(['active'], array_column($listed, 'status'));
        self::assertStringNotContainsString($key['key'], $this->auditDump());

        $this->api('POST', "/subscriptions/{$sub->getId()}/ai/keys", $owner, ['name' => 'old', 'expiresAt' => '2020-01-01T00:00:00Z']);
        $this->assertProblem(422, 'validation.failed');
        $plan = $this->api('DELETE', "/subscriptions/{$sub->getId()}/ai/keys/{$key['id']}", $owner);
        self::assertSame('ai.key.revoke', $plan['action']);
        $this->api('DELETE', "/subscriptions/{$sub->getId()}/ai/keys/{$key['id']}", $owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame(['revoked'], array_column($this->items("/subscriptions/{$sub->getId()}/ai/keys", $owner), 'status'));

        $viewer = $this->user('leser@example.test');
        $this->member($viewer, $sub, \App\Security\Role::Readonly);
        $this->api('GET', "/subscriptions/{$sub->getId()}/ai/keys", $viewer);
        self::assertSame(403, $this->statusCode());
    }

    public function testUsageIsScopedToTheCustomersOwnSubscriptions(): void
    {
        $owner = $this->user('kunde@example.test');
        $other = $this->user('andere@example.test');
        $mine = $this->subscription($this->customer('Shop', $owner), 'shop');
        $theirs = $this->subscription($this->customer('Fremd', $other), 'fremd');
        $provider = $this->provider('openai-compatible');
        $model = $this->model($provider['id'], 'm1', ['priceInPerMTok' => 1000, 'priceOutPerMTok' => 2000]);
        foreach ([[$mine, $owner], [$theirs, $other]] as [$sub, $user]) {
            $this->assign($sub->getCustomer(), $sub, [$model['id']]);
            $this->consent($sub, $this->operator, $provider['id']);
            $this->openAiAnswer('hi', 100, 50);
            $this->api('POST', '/assistant/ask', $user, ['question' => 'Hallo?', 'context' => ['subscriptionId' => $sub->getId()]]);
            self::assertSame(200, $this->statusCode());
        }

        $all = $this->api('GET', '/ai/usage', $this->operator);
        self::assertSame(['requests' => 2, 'tokensIn' => 200, 'tokensOut' => 100], array_diff_key($all['totals'], ['costEur' => 1]));
        self::assertEqualsWithDelta(0.4, $all['totals']['costEur'], 0.0001);
        $own = $this->api('GET', '/ai/usage', $owner);
        self::assertSame([1, 100, $mine->getId(), 'assistant'], [$own['totals']['requests'], $own['totals']['tokensIn'], $own['items'][0]['subscriptionId'], $own['items'][0]['purpose']]);
        $spy = $this->api('GET', '/ai/usage?subscriptionId='.$theirs->getId(), $owner);
        self::assertSame([[], 0], [$spy['items'], $spy['totals']['requests']]);
        $this->api('GET', '/ai/usage?month=2026-13', $owner);
        $this->assertProblem(422, 'validation.failed');
        self::assertSame([], $this->api('GET', '/ai/usage?month=2020-01', $this->operator)['items']);
    }
}
