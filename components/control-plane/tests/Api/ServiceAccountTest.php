<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\ServiceAccountToken;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** Service accounts (ADR-0013 no. 6): capabilities as a subset, scope, tokens (hash only), expiry, IP allowlist, rate limit, audit, no sessions, no confirming. */
final class ServiceAccountTest extends ApiTestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('operator@example.test', operator: true);
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function account(array $extra = []): array
    {
        $r = $this->api('POST', '/system/service-accounts', $this->operator, $extra + ['name' => 'Portal', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'platform']]);
        self::assertSame(201, $this->statusCode(), json_encode($r));

        return $r;
    }

    /** @return array<string, mixed> */
    private function token(string $id, int $days = 7): array
    {
        $r = $this->api('POST', "/system/service-accounts/{$id}/tokens", $this->operator, ['name' => 'Produktion', 'expiresInDays' => $days]);
        self::assertSame(201, $this->statusCode(), json_encode($r));

        return $r;
    }

    public function testCapabilitiesAreASubsetAndNeverAdministrative(): void
    {
        foreach (['serviceaccount.manage', 'integration.manage', 'approval.decide', 'audit.manage', 'support.grant', 'no.such.capability'] as $cap) {
            $this->api('POST', '/system/service-accounts', $this->operator, ['name' => 'X1', 'capabilities' => ['customer.read', $cap], 'scope' => ['level' => 'platform']]);
            $this->assertProblem(422, 'serviceaccount.capability_not_allowed', $cap);
        }
        $this->api('POST', '/system/service-accounts', $this->operator, ['name' => 'X1', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'customers', 'ids' => ['nope']]]);
        $this->assertProblem(422, 'serviceaccount.scope_invalid');
        $this->api('POST', '/system/service-accounts', $this->operator, ['name' => 'X1', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'customers']]);
        $this->assertProblem(422, 'serviceaccount.scope_invalid');
        $this->api('POST', '/system/service-accounts', $this->operator, ['name' => 'X1', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'platform'], 'ipAllowlist' => ['not-an-ip']]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/service-accounts', $this->operator, ['name' => 'X1', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'platform'], 'tokenTtlMax' => 365]);
        self::assertSame(422, $this->statusCode());
        $owner = $this->user('owner@example.test');
        $this->customer('Demo', $owner);
        $this->api('GET', '/system/service-accounts', $owner);
        self::assertSame(403, $this->statusCode());
    }

    public function testTokensShowTheValueOnceAndStoreOnlyAHash(): void
    {
        $sa = $this->account(['tokenTtlMax' => 10]);
        $this->api('POST', "/system/service-accounts/{$sa['id']}/tokens", $this->operator, ['name' => 'Zu lang', 'expiresInDays' => 11]);
        $this->assertProblem(422, 'token.max_ttl');
        $created = $this->token($sa['id']);
        self::assertStringStartsWith('nxsa_', $created['token']);
        self::assertSame(substr($created['token'], 0, 9), $created['prefix']);

        $list = $this->api('GET', "/system/service-accounts/{$sa['id']}/tokens", $this->operator);
        self::assertStringNotContainsString($created['token'], (string) json_encode($list));
        self::assertArrayNotHasKey('token', $list['items'][0]);
        $row = $this->em->getRepository(ServiceAccountToken::class)->findOneBy(['id' => $created['id']]);
        self::assertSame(hash('sha256', $created['token']), $row->tokenHash);
        self::assertSame(1, $this->api('GET', "/system/service-accounts/{$sa['id']}", $this->operator)['activeTokens']);

        $audit = json_encode(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()));
        self::assertStringNotContainsString($created['token'], (string) $audit);
        self::assertStringContainsString('service_account.token.created', (string) $audit);
    }

    public function testATokenActsOnlyWithItsCapabilitiesAndAuditsAsAnExtension(): void
    {
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $sa = $this->account();
        $token = $this->token($sa['id'])['token'];

        $got = $this->apiWithToken('GET', "/customers/{$customer->getId()}", $token);
        self::assertSame(200, $this->statusCode(), json_encode($got));
        $this->apiWithToken('GET', '/system/nodes', $token);
        self::assertSame(403, $this->statusCode(), 'a capability it does not have');
        $this->apiWithToken('GET', '/me/sessions', $token);
        $this->assertProblem(403, 'serviceaccount.operation_not_allowed');
        $this->apiWithToken('GET', '/system/service-accounts', $token);
        self::assertSame(403, $this->statusCode());

        $this->apiWithToken('PATCH', "/customers/{$customer->getId()}", $token, ['name' => 'Hacked']);
        self::assertSame(403, $this->statusCode(), 'customer.update was not granted');

        self::assertNotNull($this->em->find(\App\Entity\ServiceAccount::class, $sa['id'])->lastUsedAt);
        self::assertNotNull($this->em->getRepository(ServiceAccountToken::class)->findOneBy([])->lastUsedAt);

        // shrinking the account takes effect for tokens that already exist
        $this->api('PUT', "/system/service-accounts/{$sa['id']}", $this->operator, ['name' => 'Portal', 'capabilities' => ['serviceplan.read'], 'scope' => ['level' => 'platform']]);
        $this->apiWithToken('GET', "/customers/{$customer->getId()}", $token);
        self::assertSame(403, $this->statusCode());
    }

    public function testScopeKeepsAnAccountInsideItsCustomers(): void
    {
        $a = $this->customer('A', $this->user('a@example.test'));
        $b = $this->customer('B', $this->user('b@example.test'));
        $sa = $this->account(['capabilities' => ['customer.read', 'subscription.read'], 'scope' => ['level' => 'customers', 'ids' => [$a->getId()]]]);
        $token = $this->token($sa['id'])['token'];
        $this->apiWithToken('GET', "/customers/{$a->getId()}", $token);
        self::assertSame(200, $this->statusCode());
        $this->apiWithToken('GET', "/customers/{$b->getId()}", $token);
        self::assertSame(404, $this->statusCode(), 'outside the scope the customer does not exist for the account');
    }

    public function testExpiryRevocationDisablingAddressAndRate(): void
    {
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $path = "/customers/{$customer->getId()}";
        $sa = $this->account(['ipAllowlist' => ['203.0.113.0/24'], 'rateLimitPerMinute' => 3]);
        $created = $this->token($sa['id']);
        $token = $created['token'];
        $ok = ['REMOTE_ADDR' => '203.0.113.9'];

        $this->apiWithToken('GET', $path, $token, [], ['REMOTE_ADDR' => '198.51.100.1']);
        $this->assertProblem(403, 'auth.ip_not_allowed');
        $this->apiWithToken('GET', $path, $token, [], $ok);
        self::assertSame(200, $this->statusCode());
        self::assertSame('203.0.113.9', $this->api('GET', "/system/service-accounts/{$sa['id']}/tokens", $this->operator)['items'][0]['lastUsedIp']);

        $this->apiWithToken('GET', $path, $token, [], $ok);
        $this->apiWithToken('GET', $path, $token, [], $ok);
        $this->apiWithToken('GET', $path, $token, [], $ok);
        $this->assertProblem(429, 'serviceaccount.rate_limited');
        static::getContainer()->get('cache.app')->clear();

        $this->api('PUT', "/system/service-accounts/{$sa['id']}", $this->operator, ['name' => 'Portal', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'platform'], 'enabled' => false]);
        $this->apiWithToken('GET', $path, $token, [], $ok);
        $this->assertProblem(401, 'serviceaccount.disabled');
        $this->api('PUT', "/system/service-accounts/{$sa['id']}", $this->operator, ['name' => 'Portal', 'capabilities' => ['customer.read'], 'scope' => ['level' => 'platform'], 'enabled' => true]);
        $this->apiWithToken('GET', $path, $token, [], $ok);
        self::assertSame(200, $this->statusCode());

        $row = $this->em->find(ServiceAccountToken::class, $created['id']);
        $row->expiresAt = new \DateTimeImmutable('-1 minute');
        $this->em->flush();
        $this->apiWithToken('GET', $path, $token, [], $ok);
        self::assertSame(401, $this->statusCode(), 'expired');
        $row = $this->em->find(ServiceAccountToken::class, $created['id']); // the entity manager is reset after every request
        $row->expiresAt = new \DateTimeImmutable('+1 day');
        $this->em->flush();
        $this->apiWithToken('GET', $path, $token, [], $ok);
        self::assertSame(200, $this->statusCode());

        $this->api('DELETE', "/system/service-accounts/{$sa['id']}/tokens/{$created['id']}", $this->operator);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', $path, $token, [], $ok);
        self::assertSame(401, $this->statusCode(), 'revoked at once');
        self::assertSame('revoked', $this->api('GET', "/system/service-accounts/{$sa['id']}/tokens", $this->operator)['items'][0]['status']);
    }

    public function testAServiceAccountNeverConfirmsAPlanAndLeavesAnExtensionActorInTheAudit(): void
    {
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo', $owner);
        $sa = $this->account(['capabilities' => ['customer.read', 'customer.update']]);
        $token = $this->token($sa['id'])['token'];
        $this->apiWithToken('PATCH', "/customers/{$customer->getId()}", $token, ['name' => 'Neu', 'confirm' => true]);
        $this->assertProblem(403, 'serviceaccount.human_approval_required');

        $ai = $this->account(['name' => 'KI', 'capabilities' => ['ai.manage']]);
        $this->apiWithToken('POST', '/system/ai/providers', $this->token($ai['id'])['token'], ['type' => 'ollama', 'name' => 'Lokal', 'location' => 'local']);
        self::assertSame(201, $this->statusCode(), json_encode($this->lastProblem()));
        $events = array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll());
        $created = array_values(array_filter($events, static fn (array $e) => $e['action'] === 'ai.provider_created'));
        self::assertCount(1, $created);
        self::assertEquals(['type' => 'extension', 'id' => 'sa_'.$ai['id'], 'on_behalf_of' => $this->operator->getId()], $created[0]['actor'], 'a change through an account is audited as the extension sa_<id>, on behalf of its creator');
    }

    public function testHousekeepingRemindsBeforeExpiryAndPrunesOldDeliveries(): void
    {
        $sa = $this->account();
        $created = $this->api('POST', "/system/service-accounts/{$sa['id']}/tokens", $this->operator, ['name' => 'Bald', 'expiresInDays' => 3, 'rotationReminderDays' => 5]);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        $integration = new \App\Entity\Integration('plane', 'Plane', null, null, 'https://plane.example.org', null, [], ['type' => 'none'], [], 10, [], 1, [], false, 'x');
        $this->em->persist($integration);
        $old = new \App\Entity\IntegrationDelivery($integration->id, 'r');
        $old->receivedAt = new \DateTimeImmutable('-3 days');
        $fresh = new \App\Entity\IntegrationDelivery($integration->id, 'r');
        $this->em->persist($old);
        $this->em->persist($fresh);
        $this->em->flush();

        $housekeeping = static::getContainer()->get(\App\Integration\Housekeeping::class);
        self::assertSame(['pruned' => 1, 'reminded' => 1], $housekeeping->run());
        self::assertSame(['pruned' => 0, 'reminded' => 0], $housekeeping->run(), 'a reminder is sent once');
        self::assertCount(1, array_filter($this->em->getRepository(\App\Entity\Event::class)->findAll(), static fn (\App\Entity\Event $e) => $e->getKey() === 'service_account.token_expiring'));
    }

    public function testDeletingAnAccountRevokesItsTokens(): void
    {
        $sa = $this->account();
        $this->token($sa['id']);
        $plan = $this->api('DELETE', "/system/service-accounts/{$sa['id']}", $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame('plan.revoke_service_account_tokens', $plan['steps'][1]['key']);
        $this->api('DELETE', "/system/service-accounts/{$sa['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', "/system/service-accounts/{$sa['id']}", $this->operator);
        self::assertSame(404, $this->statusCode());
        self::assertSame(0, $this->em->getRepository(ServiceAccountToken::class)->count([]));
    }
}
