<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\AutomationRun;
use App\Entity\Event;
use App\Entity\IntegrationDelivery;
use App\Event\Events;
use App\Integration\Inbound\DeliveryProcessor;
use App\Integration\Subscription\DeliverSubscription;
use App\Integration\Subscription\DeliverSubscriptionHandler;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Integrations (ADR-0013): connection and secrets, SSRF, actions (templates, mapping, test run), inbound routes (HMAC, replay, limits), subscriptions,
 * external identifiers and the automation steps. No real call is ever made: every answer comes from the recording fake (`FakeAiHttp`), every host name from `FakeHostResolver`.
 */
final class IntegrationTest extends AiTestCase
{
    private const SECRET = 'plane-key-0123456789abcdef';

    // ───────── helpers ─────────

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function integration(string $key = 'plane', array $extra = []): array
    {
        $r = $this->api('POST', '/system/integrations', $this->operator, $extra + ['key' => $key, 'name' => 'Plane', 'baseUrl' => 'https://plane.example.org', 'healthPath' => '/api/v1/users/me/', 'auth' => ['type' => 'api_key', 'secretRef' => 'plane_api_key', 'in' => 'header', 'name' => 'X-API-Key']]);
        self::assertSame(201, $this->statusCode(), json_encode($r));

        return $r;
    }

    private function secret(string $id, string $name, string $value = self::SECRET): void
    {
        $this->api('PUT', "/system/integrations/{$id}/secrets/{$name}", $this->operator, ['value' => $value]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
    }

    /** an enabled integration whose api key is set */
    private function ready(string $key = 'plane'): array
    {
        $i = $this->integration($key);
        $this->secret($i['id'], 'plane_api_key');
        $r = $this->api('PATCH', "/system/integrations/{$i['id']}", $this->operator, ['enabled' => true]);
        self::assertTrue($r['enabled'], json_encode($r));

        return $r;
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function action(string $id, array $extra = []): array
    {
        $r = $this->api('POST', "/system/integrations/{$id}/actions", $this->operator, $extra + [
            'key' => 'get_issue', 'name' => 'Issue lesen', 'method' => 'GET', 'sideEffects' => 'read',
            'pathTemplate' => '/api/v1/issues/{{input.issue}}', 'query' => ['expand' => '{{input.expand}}'],
            'inputSchema' => ['type' => 'object', 'required' => ['issue']],
            'responseMapping' => ['title' => '$.name', 'state' => '$.state.group', 'labels' => '$.labels[*].name'],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($r));

        return $r;
    }

    private function request(int $n = 0): array
    {
        return $this->http->requests[$n];
    }

    // ───────── connection, secrets ─────────

    public function testSecretsAreWriteOnlyAndAConnectionNeedsThemToBeEnabled(): void
    {
        $i = $this->integration();
        self::assertFalse($i['enabled']);
        self::assertSame('unknown', $i['status']['state'] === 'disabled' ? 'unknown' : $i['status']['state']);
        $this->api('PATCH', "/system/integrations/{$i['id']}", $this->operator, ['enabled' => true]);
        $this->assertProblem(409, 'integration.secret_missing');

        $this->secret($i['id'], 'plane_api_key');
        $list = $this->api('GET', "/system/integrations/{$i['id']}/secrets", $this->operator);
        self::assertSame([['name' => 'plane_api_key', 'set' => true, 'usedBy' => ['auth']]], array_map(static fn (array $s) => ['name' => $s['name'], 'set' => $s['set'], 'usedBy' => $s['usedBy']], $list['items']));
        $enabled = $this->api('PATCH', "/system/integrations/{$i['id']}", $this->operator, ['enabled' => true]);
        self::assertTrue($enabled['enabled']);

        // no response, no log and no audit event ever shows the value
        $everything = json_encode([$this->api('GET', "/system/integrations/{$i['id']}", $this->operator), $list, $enabled]);
        self::assertStringNotContainsString(self::SECRET, (string) $everything);
        $audit = json_encode(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()));
        self::assertStringNotContainsString(self::SECRET, (string) $audit);
        self::assertStringContainsString('integration.secret.set', (string) $audit);

        $generated = $this->api('PUT', "/system/integrations/{$i['id']}/secrets/plane_webhook", $this->operator, ['generate' => true]);
        self::assertGreaterThanOrEqual(40, strlen($generated['value']));
        self::assertArrayNotHasKey('value', $this->api('GET', "/system/integrations/{$i['id']}/secrets", $this->operator)['items'][0]);

        $this->api('DELETE', "/system/integrations/{$i['id']}/secrets/plane_api_key", $this->operator);
        $this->assertProblem(409, 'integration.secret_in_use');
        $this->api('PUT', "/system/integrations/{$i['id']}/secrets/plane_webhook", $this->operator, ['value' => 'a', 'generate' => true]);
        self::assertSame(422, $this->statusCode());
    }

    public function testOnlyOperatorsManageIntegrations(): void
    {
        $owner = $this->user('owner@example.test');
        $this->customer('Demo', $owner);
        $this->api('GET', '/system/integrations', $owner);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', '/system/service-accounts', $owner);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/system/integrations', $owner, []);
        self::assertSame(403, $this->statusCode());
    }

    public function testBaseUrlsMustBePublicHttps(): void
    {
        $this->dns->map['internal.example'] = ['10.0.0.5'];
        $this->dns->map['mixed.example'] = ['93.184.216.34', '192.168.1.10'];
        foreach (['http://plane.example.org', 'https://127.0.0.1', 'https://10.1.2.3', 'https://169.254.169.254/latest', 'https://[::1]/', 'https://[::ffff:10.0.0.1]/', 'https://100.64.0.1', 'https://internal.example', 'https://mixed.example', 'https://unresolvable.example', 'https://user:pw@plane.example.org', 'https://plane.example.org/a?x=1'] as $url) {
            $this->api('POST', '/system/integrations', $this->operator, ['key' => 'bad', 'name' => 'Bad', 'baseUrl' => $url, 'auth' => ['type' => 'none']]);
            self::assertSame(422, $this->statusCode(), $url);
        }
        $this->api('POST', '/system/integrations', $this->operator, ['key' => 'bad', 'name' => 'Bad', 'baseUrl' => 'https://127.0.0.1', 'auth' => ['type' => 'none']]);
        $this->assertProblem(422, 'integration.url_forbidden');
        self::assertSame('private', $this->lastProblem()['params']['reason']);
        $this->api('POST', '/system/integrations', $this->operator, ['key' => 'bad', 'name' => 'Bad', 'baseUrl' => 'https://plane.example.org', 'auth' => ['type' => 'bearer']]);
        $this->assertProblem(422, 'integration.auth_invalid');
        $this->api('POST', '/system/integrations', $this->operator, ['key' => 'bad', 'name' => 'Bad', 'baseUrl' => 'https://plane.example.org', 'auth' => ['type' => 'none'], 'defaultHeaders' => ['Authorization' => 'x']]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/integrations', $this->operator, ['key' => 'bad', 'name' => 'Bad', 'baseUrl' => 'https://plane.example.org', 'auth' => ['type' => 'oauth2_client_credentials', 'tokenUrl' => 'https://evil.example/token', 'clientId' => 'x', 'secretRef' => 's']]);
        $this->assertProblem(422, 'integration.url_forbidden'); // the token URL must belong to the integration (allowlist)
    }

    public function testTheCheckIsRepeatedAtEveryCallSoDnsRebindingDoesNotHelp(): void
    {
        $i = $this->ready();
        $this->action($i['id']);
        $this->dns->map['plane.example.org'] = ['10.0.0.9']; // the name now points inward
        $r = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '1'], 'live' => true]);
        self::assertSame('integration.url_forbidden', $r['error']['code']);
        self::assertSame([], $this->http->requests, 'nothing was sent');
        $test = $this->api('POST', "/system/integrations/{$i['id']}/test", $this->operator);
        self::assertFalse($test['ok']);
        self::assertSame('ssrf', array_values(array_filter($test['checks'], static fn (array $c) => !$c['ok']))[0]['name']);
    }

    public function testTheConnectionTestChecksAndPinsTheVettedAddress(): void
    {
        $i = $this->ready();
        $this->http->json(['id' => 'me']);
        $r = $this->api('POST', "/system/integrations/{$i['id']}/test", $this->operator);
        self::assertTrue($r['ok'], json_encode($r));
        self::assertSame(['dns', 'ssrf', 'tls', 'auth', 'request'], array_column($r['checks'], 'name'));
        self::assertSame('ok', $r['status']['state']);
        $sent = $this->request();
        self::assertSame('GET', $sent['method']);
        self::assertSame('https://plane.example.org/api/v1/users/me/', $sent['url']);
        self::assertSame(['plane.example.org' => '93.184.216.34'], $sent['options']['resolve'], 'connects to the checked address');
        self::assertSame(0, $sent['options']['max_redirects'], 'no redirects');
        self::assertSame(self::SECRET, $this->headerOf($sent, 'X-API-Key'));

        $this->http->status(401);
        $bad = $this->api('POST', "/system/integrations/{$i['id']}/test", $this->operator);
        self::assertFalse($bad['ok']);
        self::assertSame('integration.auth_failed', $bad['status']['lastError']['code']);
        self::assertFalse(array_values(array_filter($bad['checks'], static fn (array $c) => $c['name'] === 'auth'))[0]['ok']);
    }

    /** @param array<string, mixed> $sent */
    private function headerOf(array $sent, string $name): ?string
    {
        foreach ((array) ($sent['options']['normalized_headers'][strtolower($name)] ?? []) as $line) {
            return trim(substr((string) $line, strlen($name) + 1));
        }

        return null;
    }

    public function testAuthTypesAreApplied(): void
    {
        $bearer = $this->integration('bearer1', ['auth' => ['type' => 'bearer', 'secretRef' => 'tok']]);
        $this->secret($bearer['id'], 'tok', 'bearer-secret-123456');
        $basic = $this->integration('basic1', ['auth' => ['type' => 'basic', 'username' => 'svc', 'secretRef' => 'pw']]);
        $this->secret($basic['id'], 'pw', 'basic-secret-123456');
        $query = $this->integration('query1', ['auth' => ['type' => 'api_key', 'in' => 'query', 'name' => 'key', 'secretRef' => 'k']]);
        $this->secret($query['id'], 'k', 'query-secret-123456');
        $oauth = $this->integration('oauth1', ['auth' => ['type' => 'oauth2_client_credentials', 'tokenUrl' => 'https://plane.example.org/oauth/token', 'clientId' => 'cid', 'secretRef' => 'cs', 'scopes' => ['read']]]);
        $this->secret($oauth['id'], 'cs', 'client-secret-123456');
        $hmac = $this->integration('hmac1', ['auth' => ['type' => 'hmac', 'algorithm' => 'hmac-sha256', 'header' => 'X-Sig', 'signedParts' => ['method', 'path', 'timestamp'], 'secretRef' => 'hs']]);
        $this->secret($hmac['id'], 'hs', 'hmac-secret-123456');

        foreach ([$bearer, $basic, $query, $oauth, $hmac] as $i) {
            $this->action($i['id'], ['key' => 'ping', 'pathTemplate' => '/ping', 'query' => [], 'inputSchema' => null, 'responseMapping' => ['ok' => '$.ok']]);
        }
        $ping = fn (array $i) => $this->api('POST', "/system/integrations/{$i['id']}/actions/ping/test", $this->operator, ['live' => true]);

        $this->http->json(['ok' => true]);
        $ping($bearer);
        self::assertSame('Bearer bearer-secret-123456', $this->headerOf($this->request(0), 'Authorization'));
        $this->http->json(['ok' => true]);
        $ping($basic);
        self::assertSame('Basic '.base64_encode('svc:basic-secret-123456'), $this->headerOf($this->request(1), 'Authorization'));
        $this->http->json(['ok' => true]);
        $ping($query);
        self::assertSame('https://plane.example.org/ping?key=query-secret-123456', $this->request(2)['url']);

        $this->http->json(['access_token' => 'oauth-token-xyz', 'expires_in' => 3600]);
        $this->http->json(['ok' => true]);
        $r = $ping($oauth);
        self::assertSame('https://plane.example.org/oauth/token', $this->request(3)['url']);
        self::assertStringContainsString('grant_type=client_credentials', (string) $this->request(3)['options']['body']);
        self::assertSame('Bearer oauth-token-xyz', $this->headerOf($this->request(4), 'Authorization'));
        self::assertTrue($r['response']['output']['ok']);
        $this->http->json(['ok' => true]); // the token is cached: no second token request
        $ping($oauth);
        self::assertSame(6, count($this->http->requests));

        $this->http->json(['ok' => true]);
        $ping($hmac);
        $sent = $this->request(6);
        $ts = $this->headerOf($sent, 'X-Nexus-Timestamp');
        self::assertSame(hash_hmac('sha256', "GET\n/ping\n{$ts}", 'hmac-secret-123456'), $this->headerOf($sent, 'X-Sig'));
        self::assertStringNotContainsString('secret-123456', (string) json_encode($r));
    }

    // ───────── actions ─────────

    public function testActionDryRunMasksSecretsAndLiveRunMapsTheAnswer(): void
    {
        $i = $this->ready();
        $this->action($i['id']);
        $dry = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => 'a/b c', 'expand' => 'state']]);
        self::assertFalse($dry['live']);
        self::assertSame('https://plane.example.org/api/v1/issues/a%2Fb%20c?expand=state', $dry['request']['url'], 'path values are URL-encoded');
        self::assertSame('***', $dry['request']['headers']['X-API-Key']);
        self::assertSame([], $this->http->requests, 'a dry run sends nothing');
        $missing = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => []]);
        self::assertSame('integrationaction.missing_input', $missing['warnings'][0]['code']);

        $this->http->json(['name' => 'Fix it', 'state' => ['group' => 'started'], 'labels' => [['name' => 'a'], ['name' => 'b']], 'api_key' => 'leaked-key-123456', 'note' => 'Bearer abcdefghijklmnop']);
        $live = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '7'], 'live' => true]);
        self::assertSame(['title' => 'Fix it', 'state' => 'started', 'labels' => ['a', 'b'], 'httpStatus' => 200], (array) $live['response']['output']);
        self::assertSame('***', $live['response']['bodyExcerpt']['api_key'], 'the answer is redacted');
        self::assertStringNotContainsString('abcdefghijklmnop', (string) json_encode($live));
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($live));

        $this->http->json(['error' => 'boom'], 500);
        $failed = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '7'], 'live' => true]);
        self::assertSame('integration.action_failed', $failed['error']['code']);
        self::assertSame(500, $failed['error']['params']['httpStatus']);

        $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => []], );
        $this->http->json(['x' => 1]);
        $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['expand' => 'x'], 'live' => true]);
        self::assertSame('integrationaction.input_invalid', $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['expand' => 'x'], 'live' => true])['error']['code']);
    }

    public function testRedirectsAreNotFollowedAndAnswersAreBounded(): void
    {
        $i = $this->ready();
        $this->action($i['id'], ['responseMaxBytes' => 1024]);
        $this->http->queueRaw(new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://169.254.169.254/']]));
        $r = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '1'], 'live' => true]);
        self::assertSame('integration.action_failed', $r['error']['code']);
        self::assertCount(1, $this->http->requests, 'the Location header was not followed');
        $this->http->json(['big' => str_repeat('x', 5000)]);
        $big = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '1'], 'live' => true]);
        self::assertSame('integration.response_too_large', $big['error']['code']);
    }

    public function testActionTemplatesAreLogicFree(): void
    {
        $i = $this->ready();
        $bad = function (array $extra, string $code, ?string $reason = null) use ($i): void {
            $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, $extra + ['key' => 'x1', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/a']);
            $this->assertProblem(422, $code, json_encode($extra));
            $reason === null || self::assertSame($reason, $this->lastProblem()['params']['reason']);
        };
        $bad(['pathTemplate' => 'https://evil.example/x'], 'integrationaction.template_invalid', 'host_in_path');
        $bad(['pathTemplate' => '//evil.example/x'], 'integrationaction.template_invalid', 'host_in_path');
        $bad(['pathTemplate' => '/a/{{input.x | system}}'], 'integrationaction.template_invalid');
        $bad(['pathTemplate' => '/a/{{env.HOME}}'], 'integrationaction.template_invalid');
        $bad(['pathTemplate' => '/a/{{ input.x ? 1 : 2 }}'], 'integrationaction.template_invalid');
        $bad(['body' => ['t' => '{{secret:plane_api_key}}']], 'integrationaction.template_invalid');
        $bad(['method' => 'POST', 'sideEffects' => 'write', 'retries' => ['max' => 2]], 'integrationaction.retry_unsafe');
        $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, ['key' => 'x1', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/a', 'headers' => ['Authorization' => 'x']]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, ['key' => 'x1', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/a', 'responseMapping' => ['a' => '$..x']]);
        self::assertSame(422, $this->statusCode(), 'no recursive descent');
        $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, ['key' => 'x1', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/a', 'responseMapping' => ['a' => '$.items[?(@.price > 1)]']]);
        self::assertSame(422, $this->statusCode(), 'no filter expressions');
        $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, ['key' => 'x1', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/a', 'inputSchema' => ['$ref' => 'https://evil.example/s.json']]);
        self::assertSame(422, $this->statusCode(), 'no external schema');

        // a write action with a retry needs an idempotency key; the payload of a substituted value is never parsed again
        $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, ['key' => 'post1', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/p', 'body' => ['t' => '{{input.t}}'], 'idempotencyKeyTemplate' => 'nx-{{run.id}}-{{step.id}}', 'retries' => ['max' => 2]]);
        self::assertSame(201, $this->statusCode());
        $this->http->json(['id' => 1]);
        $this->api('POST', "/system/integrations/{$i['id']}/actions/post1/test", $this->operator, ['input' => ['t' => '{{secret:plane_api_key}} {{input.t}}'], 'live' => true, 'confirmWrite' => true]);
        self::assertSame(['t' => '{{secret:plane_api_key}} {{input.t}}'], $this->http->body(0));
        self::assertStringNotContainsString(self::SECRET, (string) $this->request(0)['options']['body']);
        self::assertSame('nx-test-test', $this->headerOf($this->request(0), 'Idempotency-Key'));
    }

    public function testWriteActionsNeedConfirmationAndRetryOnlyWhenSafe(): void
    {
        $i = $this->ready();
        $this->api('POST', "/system/integrations/{$i['id']}/actions", $this->operator, ['key' => 'create', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/issues', 'body' => ['name' => '{{input.title}}'], 'idempotencyKeyTemplate' => 'k-{{run.id}}', 'retries' => ['max' => 2, 'backoffSeconds' => 1, 'on' => ['http_5xx']], 'responseMapping' => ['id' => '$.id']]);
        $this->api('POST', "/system/integrations/{$i['id']}/actions/create/test", $this->operator, ['input' => ['title' => 'T'], 'live' => true]);
        $this->assertProblem(422, 'integrationaction.write_not_confirmed');
        self::assertSame([], $this->http->requests);
        $this->http->json([], 503);
        $this->http->json(['id' => 'i1'], 201);
        $r = $this->api('POST', "/system/integrations/{$i['id']}/actions/create/test", $this->operator, ['input' => ['title' => 'T'], 'live' => true, 'confirmWrite' => true]);
        self::assertSame('i1', $r['response']['output']['id']);
        self::assertCount(2, $this->http->requests, 'one retry after the 503');
    }

    // ───────── inbound routes ─────────

    /** @return array{integration: array<string, mixed>, secret: string} */
    private function portal(array $route = []): array
    {
        $i = $this->integration('portal', ['baseUrl' => 'https://portal.example.org', 'auth' => ['type' => 'none']]);
        $secret = $this->api('PUT', "/system/integrations/{$i['id']}/secrets/portal_webhook", $this->operator, ['generate' => true])['value'];
        $this->api('POST', "/system/integrations/{$i['id']}/routes", $this->operator, $route + [
            'key' => 'customer_created', 'description' => 'Kunde angelegt',
            'verification' => ['type' => 'hmac', 'secretRef' => 'portal_webhook', 'algorithm' => 'hmac-sha256', 'signatureHeader' => 'X-Portal-Signature', 'signatureFormat' => 'prefixed_hex', 'signaturePrefix' => 'sha256=', 'signedPayload' => 'timestamp_dot_body', 'timestampHeader' => 'X-Portal-Timestamp', 'toleranceSeconds' => 300],
            'dedupeKeyPath' => '$.id', 'maxBodyBytes' => 4096,
            'payloadSchema' => ['type' => 'object', 'required' => ['id', 'customer'], 'properties' => ['customer' => ['type' => 'object', 'required' => ['id']]]],
            'mapping' => ['params' => ['portalCustomerId' => '$.customer.id', 'name' => '$.customer.name', 'email' => '$.customer.email'], 'required' => ['portalCustomerId']],
        ]);
        self::assertSame(201, $this->statusCode(), json_encode($this->lastProblem()));
        $this->api('PATCH', "/system/integrations/{$i['id']}", $this->operator, ['enabled' => true]);

        return ['integration' => $i, 'secret' => $secret];
    }

    /** @param array<string, string> $server */
    private function hook(string $routeKey, string $body, string $secret, array $server = [], ?int $timestamp = null, ?string $signature = null, string $integration = 'portal'): int
    {
        $ts = (string) ($timestamp ?? time());
        $signature ??= 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);
        $this->client->request('POST', "/api/v1/hooks/i/{$integration}/{$routeKey}", server: $server + ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PORTAL_TIMESTAMP' => $ts, 'HTTP_X_PORTAL_SIGNATURE' => $signature], content: $body);

        return $this->statusCode();
    }

    /** @return list<Event> */
    private function eventsOf(string $key): array
    {
        return array_values(array_filter($this->em->getRepository(Event::class)->findAll(), static fn (Event $e) => $e->getKey() === $key));
    }

    private const BODY = '{"id":"evt_1","customer":{"id":"c-77","name":"Acme","email":"a@acme.test","password":"hunter2hunter2"}}';

    public function testAnInboundRouteVerifiesMapsAndRaisesAnEvent(): void
    {
        $p = $this->portal();
        $url = $this->api('GET', "/system/integrations/{$p['integration']['id']}/routes/customer_created", $this->operator)['url'];
        self::assertStringEndsWith('/api/v1/hooks/i/portal/customer_created', $url);

        self::assertSame(202, $this->hook('customer_created', self::BODY, $p['secret']));
        $accepted = json_decode($this->client->getResponse()->getContent(), true);
        self::assertTrue($accepted['accepted']);
        self::assertFalse($accepted['duplicate']);
        $events = $this->eventsOf('integration.portal.customer_created');
        self::assertCount(1, $events);
        self::assertSame(['portalCustomerId' => 'c-77', 'name' => 'Acme', 'email' => 'a@acme.test', 'deliveryId' => $accepted['deliveryId']], $events[0]->getParams());

        $delivery = $this->api('GET', "/system/integrations/{$p['integration']['id']}/deliveries/{$accepted['deliveryId']}", $this->operator);
        self::assertSame('processed', $delivery['status']);
        self::assertSame('ok', $delivery['verification']['result']);
        self::assertSame('***', $delivery['payload']['body']['customer']['password'], 'the stored payload is redacted');
        self::assertStringNotContainsString('hunter2', (string) json_encode($delivery));
        self::assertArrayNotHasKey('x-portal-signature', (array) $delivery['payload']['headers'], 'no signature header is kept');
        self::assertStringNotContainsString($p['secret'], (string) json_encode($delivery));
    }

    public function testVerificationMatrix(): void
    {
        $p = $this->portal();
        $id = $p['integration']['id'];
        $deliveries = fn () => $this->api('GET', "/system/integrations/{$id}/deliveries", $this->operator)['items'];

        self::assertSame(401, $this->hook('customer_created', self::BODY, $p['secret'], signature: 'sha256='.str_repeat('0', 64)));
        $this->assertProblem(401, 'integration.hook_signature_invalid');
        self::assertSame(401, $this->hook('customer_created', self::BODY, 'another-secret'));
        self::assertSame(401, $this->hook('customer_created', self::BODY, $p['secret'], signature: 'nonsense'));
        self::assertSame(401, $this->hook('customer_created', self::BODY."\n", $p['secret'], signature: 'sha256='.hash_hmac('sha256', time().'.'.self::BODY, $p['secret'])), 'a changed body');

        self::assertSame(401, $this->hook('customer_created', self::BODY, $p['secret'], timestamp: time() - 3600));
        $this->assertProblem(401, 'integration.hook_timestamp_stale');
        self::assertSame(401, $this->hook('customer_created', self::BODY, $p['secret'], timestamp: time() + 3600));

        self::assertSame(413, $this->hook('customer_created', '{"id":"x","customer":{"id":"1"},"pad":"'.str_repeat('a', 5000).'"}', $p['secret']));
        $this->assertProblem(413, 'integration.hook_payload_too_large');
        self::assertSame(422, $this->hook('customer_created', '{"id":"x"}', $p['secret']));
        $this->assertProblem(422, 'integration.hook_payload_invalid');
        self::assertSame(422, $this->hook('customer_created', 'not json', $p['secret']));

        $rejected = array_filter($deliveries(), static fn (array $d) => $d['status'] === 'rejected');
        self::assertCount(9, $rejected);
        self::assertEqualsCanonicalizing(['signature_invalid', 'timestamp_stale', 'payload_too_large', 'payload_invalid'], array_values(array_unique(array_map(static fn (array $d) => $d['verification']['result'], $rejected))));
        self::assertSame([], $this->eventsOf('integration.portal.customer_created'), 'nothing rejected raised an event');
        foreach ($this->api('GET', "/system/integrations/{$id}/deliveries", $this->operator)['items'] as $d) {
            self::assertArrayNotHasKey('payload', $d, 'the list never carries payloads');
        }
        $one = $this->api('GET', "/system/integrations/{$id}/deliveries/".array_values($rejected)[0]['id'], $this->operator);
        self::assertNull($one['payload'], 'a rejected request keeps no payload');
        self::assertContains('integration.delivery_rejected', array_map(static fn (Event $e) => $e->getKey(), $this->em->getRepository(Event::class)->findAll()));
    }

    public function testReplayIsStoppedByDeduplication(): void
    {
        $p = $this->portal();
        self::assertSame(202, $this->hook('customer_created', self::BODY, $p['secret']));
        self::assertSame(202, $this->hook('customer_created', self::BODY, $p['secret'], timestamp: time() + 5)); // same message id, fresh signature
        $second = json_decode($this->client->getResponse()->getContent(), true);
        self::assertTrue($second['duplicate']);
        self::assertCount(1, $this->eventsOf('integration.portal.customer_created'));
        $dup = $this->api('GET', "/system/integrations/{$p['integration']['id']}/deliveries/{$second['deliveryId']}", $this->operator);
        self::assertSame('duplicate', $dup['status']);
        self::assertNotNull($dup['duplicateOf']);
    }

    public function testRoutesCanBeLimitedByIpAndRate(): void
    {
        $p = $this->portal(['ipAllowlist' => ['203.0.113.0/24'], 'rateLimitPerMinute' => 3, 'dedupeKeyPath' => null]);
        self::assertSame(403, $this->hook('customer_created', self::BODY, $p['secret'], ['REMOTE_ADDR' => '198.51.100.7']));
        $this->assertProblem(403, 'integration.hook_ip_not_allowed');
        self::assertSame(202, $this->hook('customer_created', self::BODY, $p['secret'], ['REMOTE_ADDR' => '203.0.113.9']));
        self::assertSame(202, $this->hook('customer_created', self::BODY.' ', $p['secret'], ['REMOTE_ADDR' => '203.0.113.9']));
        self::assertSame(429, $this->hook('customer_created', self::BODY.'  ', $p['secret'], ['REMOTE_ADDR' => '203.0.113.9']));
        $this->assertProblem(429, 'integration.hook_rate_limited');
    }

    public function testUnknownAndDisabledRoutesLookTheSame(): void
    {
        $p = $this->portal();
        $this->hook('nope', self::BODY, $p['secret']);
        $unknown = $this->client->getResponse()->getContent();
        $this->hook('nope', self::BODY, $p['secret'], integration: 'ghost');
        self::assertSame($unknown, $this->client->getResponse()->getContent());
        $this->api('PATCH', "/system/integrations/{$p['integration']['id']}", $this->operator, ['enabled' => false]); // the emergency switch
        self::assertSame(404, $this->hook('customer_created', self::BODY, $p['secret']));
        self::assertSame($unknown, $this->client->getResponse()->getContent());
        $this->assertProblem(404, 'integration.hook_not_found');
        $this->api('PATCH', "/system/integrations/{$p['integration']['id']}", $this->operator, ['enabled' => true]);
        $this->api('PUT', "/system/integrations/{$p['integration']['id']}/routes/customer_created", $this->operator, array_merge($this->api('GET', "/system/integrations/{$p['integration']['id']}/routes/customer_created", $this->operator), ['enabled' => false]));
        self::assertSame(404, $this->hook('customer_created', self::BODY, $p['secret']));
    }

    public function testASharedTokenRouteAndNoneNeedsAnAllowlist(): void
    {
        $i = $this->integration('tok', ['auth' => ['type' => 'none']]);
        $secret = $this->api('PUT', "/system/integrations/{$i['id']}/secrets/shared", $this->operator, ['generate' => true])['value'];
        $this->api('POST', "/system/integrations/{$i['id']}/routes", $this->operator, ['key' => 'ping', 'verification' => ['type' => 'none']]);
        $this->assertProblem(422, 'integrationroute.verification_required');
        $this->api('POST', "/system/integrations/{$i['id']}/routes", $this->operator, ['key' => 'ping', 'verification' => ['type' => 'shared_token', 'secretRef' => 'shared', 'signatureHeader' => 'X-Token'], 'mapping' => ['params' => ['a' => '$.a']]]);
        self::assertSame(201, $this->statusCode());
        $this->api('PATCH', "/system/integrations/{$i['id']}", $this->operator, ['enabled' => true]);
        $this->client->request('POST', '/api/v1/hooks/i/tok/ping', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TOKEN' => 'wrong'], content: '{"a":1}');
        self::assertSame(401, $this->statusCode());
        $this->client->request('POST', '/api/v1/hooks/i/tok/ping', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TOKEN' => $secret], content: '{"a":1}');
        self::assertSame(202, $this->statusCode());
        self::assertCount(1, $this->eventsOf('integration.tok.ping'));
    }

    public function testRequiredParametersAndRedelivery(): void
    {
        $p = $this->portal();
        $body = '{"id":"evt_9","customer":{"id":"c-1"}}';
        self::assertSame(202, $this->hook('customer_created', $body, $p['secret']));
        $first = json_decode($this->client->getResponse()->getContent(), true)['deliveryId'];
        $again = $this->api('POST', "/system/integrations/{$p['integration']['id']}/deliveries/{$first}/redeliver", $this->operator);
        self::assertSame(202, $this->statusCode());
        self::assertSame($first, $again['redeliveryOf']);
        self::assertCount(2, $this->eventsOf('integration.portal.customer_created'), 'the duplicate rule is bypassed');

        // a mapping that cannot be completed marks the delivery failed
        $i = $p['integration']['id'];
        $route = $this->api('GET', "/system/integrations/{$i}/routes/customer_created", $this->operator);
        $route['mapping']['required'] = ['portalCustomerId', 'email'];
        $this->api('PUT', "/system/integrations/{$i}/routes/customer_created", $this->operator, $route);
        self::assertSame(202, $this->hook('customer_created', '{"id":"evt_10","customer":{"id":"c-2"}}', $p['secret']));
        $failed = $this->api('GET', "/system/integrations/{$i}/deliveries?status=failed", $this->operator)['items'];
        self::assertCount(1, $failed);
        self::assertSame('integration.mapping_failed', $failed[0]['error']['code']);
        $this->api('POST', "/system/integrations/{$i}/deliveries/{$failed[0]['id']}/redeliver", $this->operator);
        self::assertSame(202, $this->statusCode());
    }

    public function testExternalIdentifiersAreResolvedIntoEventIds(): void
    {
        $p = $this->portal();
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Acme', $owner);
        $i = $p['integration']['id'];
        $route = $this->api('GET', "/system/integrations/{$i}/routes/customer_created", $this->operator);
        $route['mapping']['resolve'] = [['param' => 'portalCustomerId', 'resourceType' => 'customer']];
        $this->api('PUT', "/system/integrations/{$i}/routes/customer_created", $this->operator, $route);

        $ref = $this->api('PUT', "/external-refs/customer/{$customer->getId()}/portal", $this->operator, ['externalId' => 'c-77', 'url' => 'https://portal.example.org/customers/c-77']);
        self::assertSame('c-77', $ref['externalId']);
        $other = $this->customer('Other', $this->user('other@example.test'));
        $this->api('PUT', "/external-refs/customer/{$other->getId()}/portal", $this->operator, ['externalId' => 'c-77']);
        $this->assertProblem(409, 'externalref.exists');
        $this->api('PUT', "/external-refs/customer/{$customer->getId()}/portal", $this->operator, ['externalId' => 'c-78', 'url' => 'https://evil.example/x']);
        self::assertSame(422, $this->statusCode());
        $this->api('PUT', "/external-refs/customer/NOPE/portal", $this->operator, ['externalId' => 'z']);
        self::assertSame(404, $this->statusCode());

        $found = $this->api('GET', '/external-refs/resolve?integrationId=portal&externalId=c-77', $this->operator)['items'];
        self::assertSame([['resourceType' => 'customer', 'resourceId' => $customer->getId()]], array_map(static fn (array $m) => ['resourceType' => $m['resourceType'], 'resourceId' => $m['resourceId']], $found));
        self::assertSame([], $this->api('GET', '/external-refs/resolve?integrationId=portal&externalId=unknown', $this->operator)['items']);

        $this->hook('customer_created', self::BODY, $p['secret']);
        self::assertSame($customer->getId(), $this->eventsOf('integration.portal.customer_created')[0]->getIds()['customerId']);
        $this->api('DELETE', "/external-refs/customer/{$customer->getId()}/portal", $this->operator);
        self::assertSame(204, $this->statusCode());
    }

    // ───────── automations ─────────

    public function testARouteStartsAPlatformAutomationAndStepsCallActions(): void
    {
        $p = $this->portal();
        $plane = $this->ready();
        $this->action($plane['id']);
        $this->api('POST', "/system/integrations/{$plane['id']}/actions", $this->operator, ['key' => 'comment', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/c', 'body' => ['t' => '{{input.t}}'], 'responseMapping' => ['id' => '$.id']]);

        $steps = [
            ['id' => 'ref', 'type' => 'lookup_ref', 'config' => ['integrationKey' => 'portal', 'externalId' => '{{trigger.params.portalCustomerId}}', 'resourceType' => 'customer']],
            ['id' => 'read', 'type' => 'integration_action', 'config' => ['integrationKey' => 'plane', 'actionKey' => 'get_issue', 'input' => ['issue' => '{{trigger.params.portalCustomerId}}']]],
        ];
        $definition = fn (array $s) => ['subscriptionId' => null, 'name' => 'Portal zu Plane', 'enabled' => true, 'trigger' => ['type' => 'integration_route', 'integrationKey' => 'portal', 'routeKey' => 'customer_created'], 'steps' => $s];

        // a write action without an approval before it cannot be saved
        $bad = $this->api('POST', '/automations', $this->operator, $definition([...$steps, ['id' => 'w', 'type' => 'integration_action', 'config' => ['integrationKey' => 'plane', 'actionKey' => 'comment', 'input' => ['t' => 'x']]]]));
        $this->assertProblem(422, 'automation.invalid');
        self::assertSame(['stepId' => 'w', 'reason' => 'write_action_needs_approval'], $this->lastProblem()['params']);
        $this->api('POST', '/automations', $this->operator, $definition([['id' => 'u', 'type' => 'integration_action', 'config' => ['integrationKey' => 'nope', 'actionKey' => 'x']]]));
        self::assertSame('integration_unknown', $this->lastProblem()['params']['reason']);
        $this->api('POST', '/automations', $this->operator, $definition([['id' => 'u', 'type' => 'integration_action', 'config' => ['integrationKey' => 'plane', 'actionKey' => 'nope']]]));
        self::assertSame('action_unknown', $this->lastProblem()['params']['reason']);
        $this->api('POST', '/automations', $this->operator, ['trigger' => ['type' => 'integration_route', 'integrationKey' => 'portal', 'routeKey' => 'ghost']] + $definition($steps));
        self::assertSame('route_unknown', $this->lastProblem()['params']['reason']);

        $automation = $this->api('POST', '/automations', $this->operator, $definition($steps));
        self::assertSame(201, $this->statusCode(), json_encode($automation));
        $this->http->json(['name' => 'Fix', 'state' => ['group' => 'done'], 'labels' => []]);
        self::assertSame(202, $this->hook('customer_created', self::BODY, $p['secret']));

        $runs = $this->em->getRepository(AutomationRun::class)->findAll();
        self::assertCount(1, $runs);
        self::assertSame('integration_route', $runs[0]->getTriggerType());
        self::assertSame('succeeded', $runs[0]->getStatus(), json_encode($runs[0]->getSteps()));
        $recorded = $runs[0]->getSteps();
        self::assertFalse($recorded[0]['output']['found']);
        self::assertSame('done', $recorded[1]['output']['state']);
        self::assertSame('GET', $this->request()['method']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($recorded));

        // marked safe (with the operator's confirmation), the write action runs without an approval
        $this->api('PUT', "/system/integrations/{$plane['id']}/actions/comment", $this->operator, ['key' => 'comment', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/c', 'safeForAutomations' => true]);
        $ok = $this->api('POST', '/automations', $this->operator, ['name' => 'Safe'] + $definition([['id' => 'w', 'type' => 'integration_action', 'config' => ['integrationKey' => 'plane', 'actionKey' => 'comment', 'input' => ['t' => 'x']]]]));
        self::assertSame(201, $this->statusCode(), json_encode($ok));
        $audit = array_map(static fn (AuditEvent $e) => $e->toArray()['action'], $this->em->getRepository(AuditEvent::class)->findAll());
        self::assertContains('integration.action.marked_safe', $audit);

        // changing it to `read` and back to `write` removes the mark again
        $this->api('PUT', "/system/integrations/{$plane['id']}/actions/comment", $this->operator, ['key' => 'comment', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/c']);
        $back = $this->api('PUT', "/system/integrations/{$plane['id']}/actions/comment", $this->operator, ['key' => 'comment', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/c', 'safeForAutomations' => true]);
        self::assertFalse($back['safeForAutomations'], 'the mark does not survive a change from read to write');
    }

    public function testSubscriptionsSendOnlyParamsAndIdsAndNeverLoop(): void
    {
        $plane = $this->ready();
        $this->api('POST', "/system/integrations/{$plane['id']}/actions", $this->operator, ['key' => 'notify', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/hooks', 'body' => ['text' => '{{input.text}}']]);
        $sub = $this->api('POST', "/system/integrations/{$plane['id']}/subscriptions", $this->operator, ['name' => 'Fehler', 'eventPattern' => 'service.health_failed', 'filter' => ['minSeverity' => 'warning'], 'target' => ['actionKey' => 'notify'], 'transform' => ['text' => 'Dienst {{event.params.service}} ({{event.severity}}) {{event.ids.serviceId}}']]);
        self::assertSame(201, $this->statusCode(), json_encode($sub));
        $this->api('POST', "/system/integrations/{$plane['id']}/subscriptions", $this->operator, ['name' => 'Loop', 'eventPattern' => 'integration.plane.*', 'target' => ['rawPath' => '/x']]);
        $this->assertProblem(422, 'integrationsubscription.loop');
        $this->api('POST', "/system/integrations/{$plane['id']}/subscriptions", $this->operator, ['name' => 'Both', 'eventPattern' => 'service.*', 'target' => ['rawPath' => '/x', 'actionKey' => 'notify']]);
        self::assertSame(422, $this->statusCode());

        $transport = static::getContainer()->get('messenger.transport.delivery');
        $event = static::getContainer()->get(Events::class)->publish('service.health_failed', ['service' => 'web', 'subscription' => 'Shop', 'detail' => 'customer secret content'], ['serviceId' => 'S1']);
        $sent = array_values(array_filter(array_map(static fn ($e) => $e->getMessage(), $transport->getSent()), static fn ($m) => $m instanceof DeliverSubscription));
        self::assertCount(1, $sent);
        $this->http->json(['ok' => true]);
        static::getContainer()->get(DeliverSubscriptionHandler::class)($sent[0]);
        self::assertSame(['text' => 'Dienst web (warning) S1'], $this->http->body(0));
        self::assertStringNotContainsString('customer secret content', (string) $this->request(0)['options']['body']);
        $row = $this->api('GET', "/system/integrations/{$plane['id']}/subscriptions/{$sub['id']}", $this->operator);
        self::assertTrue($row['lastDelivery']['ok']);

        // the own events of the integration are never sent back
        $count = static fn (): int => count(array_filter($transport->getSent(), static fn ($e) => $e->getMessage() instanceof DeliverSubscription));
        $before = $count();
        static::getContainer()->get(Events::class)->publish('integration.delivery_rejected', ['integration' => 'x', 'route' => 'r', 'reason' => 'y'], ['integrationId' => $plane['id']]);
        self::assertSame($before, $count(), 'a subscription to a different pattern does not match');
    }

    // ───────── cards, SSO ─────────

    public function testCardsRenderForVisibleResourcesAndNeverBreakThePage(): void
    {
        $portal = $this->ready('portal');
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Acme', $owner);
        $stranger = $this->user('x@example.test');
        $this->customer('Other', $stranger);
        $this->api('POST', "/system/integrations/{$portal['id']}/actions", $this->operator, ['key' => 'list_invoices', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/api/customers/{{input.customer}}/invoices', 'responseMapping' => ['items' => '$.items']]);
        $this->api('POST', "/system/integrations/{$portal['id']}/actions", $this->operator, ['key' => 'write1', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/w']);
        $card = ['key' => 'invoices', 'title' => ['de' => 'Rechnungen', 'en' => 'Invoices'], 'type' => 'list', 'placement' => 'customer_overview', 'actionKey' => 'list_invoices', 'actionInput' => ['customer' => '{{resource.externalId}}'], 'cacheTtlSeconds' => 0, 'itemsPath' => '$.items', 'fields' => ['title' => '$.number', 'value' => '$.amount', 'status' => '$.state', 'link' => '$.url'], 'statusMap' => ['paid' => 'ok', 'overdue' => 'critical'], 'visibilityCapability' => 'customer.read'];
        $this->api('POST', "/system/integrations/{$portal['id']}/cards", $this->operator, ['actionKey' => 'write1'] + $card);
        $this->assertProblem(422, 'integrationcard.action_not_read');
        $this->api('POST', "/system/integrations/{$portal['id']}/cards", $this->operator, $card);
        self::assertSame(201, $this->statusCode());

        self::assertSame([], $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $owner)['items'], 'no link to the integration, no card');
        $this->api('PUT', "/external-refs/customer/{$customer->getId()}/portal", $this->operator, ['externalId' => 'c-77']);
        $this->http->json(['items' => [['number' => 'R-1', 'amount' => '10 EUR', 'state' => 'paid', 'url' => 'https://plane.example.org/i/1'], ['number' => 'R-2', 'amount' => '5 EUR', 'state' => 'overdue', 'url' => 'https://evil.example/i/2'], ['number' => '<b>R-3</b>', 'amount' => '1', 'state' => 'weird', 'url' => 'javascript:alert(1)']]]);
        $cards = $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $owner)['items'];
        self::assertCount(1, $cards);
        self::assertSame('ok', $cards[0]['state']);
        self::assertSame('Rechnungen', $cards[0]['title']);
        self::assertSame(['ok', 'critical', 'neutral'], array_column($cards[0]['items'], 'status'));
        self::assertSame(['https://plane.example.org/i/1', null, null], array_column($cards[0]['items'], 'link'), 'links only to the integration hosts, https only');
        self::assertSame('<b>R-3</b>', $cards[0]['items'][2]['title'], 'text stays text');
        self::assertSame('/api/customers/c-77/invoices', parse_url($this->request()['url'], PHP_URL_PATH));

        $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $stranger);
        self::assertSame(404, $this->statusCode(), 'not in the scope of the viewer');

        $this->http->json([], 500); // the system fails: the page still answers 200
        $down = $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame('stale', $down['items'][0]['state'], 'the last good value is shown, marked stale');
        static::getContainer()->get('cache.app')->clear();
        $this->http->json([], 500);
        self::assertSame('unavailable', $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $owner)['items'][0]['state']);
        $this->dns->map['portal.example.org'] = ['10.0.0.1'];
        self::assertSame('unavailable', $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $owner)['items'][0]['state']);
        $this->api('PATCH', "/system/integrations/{$portal['id']}", $this->operator, ['enabled' => false]);
        self::assertSame([], $this->api('GET', "/cards?placement=customer_overview&resourceId={$customer->getId()}", $owner)['items']);
    }

    public function testSsoLinkIsSignedShortLivedAndScoped(): void
    {
        $i = $this->ready('portal');
        $this->api('PUT', "/system/integrations/{$i['id']}", $this->operator, ['key' => 'portal', 'name' => 'Portal', 'baseUrl' => 'https://plane.example.org', 'auth' => $i['auth'], 'sso' => ['enabled' => true, 'allowedPaths' => ['/customers/*'], 'allowedScopes' => ['profile', 'portal']]]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $link = $this->api('POST', "/integrations/{$i['id']}/sso-link", $this->operator, ['path' => '/customers/7', 'scopes' => ['profile']]);
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
        [$h, $c, $s] = explode('.', $query['nx_sso']);
        $b64 = static fn (string $v): string => (string) base64_decode(strtr($v, '-_', '+/'));
        $header = json_decode($b64($h), true);
        $claims = json_decode($b64($c), true);
        self::assertSame('EdDSA', $header['alg']);
        self::assertSame('integration:portal', $claims['aud']);
        self::assertLessThanOrEqual(60, $claims['exp'] - $claims['iat']);
        self::assertSame('operator@example.test', $claims['email']);
        self::assertSame(32, strlen($claims['jti']));

        $jwks = $this->rawApi('GET', '/integrations/sso/jwks')['keys'][0];
        self::assertSame($header['kid'], $jwks['kid']);
        $der = hex2bin('302a300506032b6570032100').$b64($jwks['x']);
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n");
        self::assertSame(1, openssl_verify($h.'.'.$c, $b64($s), $key, 0), 'the portal can verify the assertion with the JWKS key');

        $this->api('POST', "/integrations/{$i['id']}/sso-link", $this->operator, ['path' => '/admin', 'scopes' => []]);
        $this->assertProblem(422, 'integration.sso_path_not_allowed');
        $this->api('POST', "/integrations/{$i['id']}/sso-link", $this->operator, ['path' => '/customers/7', 'scopes' => ['root']]);
        $this->assertProblem(403, 'integration.sso_scope_not_allowed');
    }

    public function testEveryTemplateAppliesAndStartsSwitchedOff(): void
    {
        $templates = $this->api('GET', '/system/integrations/templates', $this->operator)['items'];
        self::assertSame(['plane', 'client_portal'], array_column($templates, 'id'));
        foreach ($templates as $t) {
            $i = $this->api('POST', '/system/integrations', $this->operator, $t['integration'] + ['applyTemplate' => true, 'templateId' => $t['id']] + ['key' => 'k_'.$t['id']]);
            self::assertSame(201, $this->statusCode(), json_encode($i));
            self::assertFalse($i['enabled']);
            self::assertSame(count($t['routes'] ?? []), $i['counts']['routes']);
            self::assertSame(count($t['actions'] ?? []), $i['counts']['actions']);
            foreach ($this->api('GET', "/system/integrations/{$i['id']}/routes", $this->operator)['items'] as $route) {
                self::assertFalse($route['enabled']);
            }
        }
        self::assertNotEmpty($templates[0]['unverified']);
    }

    public function testDeletingAnIntegrationNamesTheAutomationsAndSwitchesThemOff(): void
    {
        $i = $this->ready();
        $this->action($i['id']);
        $a = $this->api('POST', '/automations', $this->operator, ['subscriptionId' => null, 'name' => 'Liest', 'enabled' => true, 'trigger' => ['type' => 'event', 'pattern' => 'service.*'], 'steps' => [['id' => 'r', 'type' => 'integration_action', 'config' => ['integrationKey' => 'plane', 'actionKey' => 'get_issue', 'input' => ['issue' => '1']]]]]);
        self::assertSame(201, $this->statusCode(), json_encode($a));
        $plan = $this->api('DELETE', "/system/integrations/{$i['id']}", $this->operator);
        self::assertSame(200, $this->statusCode());
        self::assertContains('plan.integration_automations_broken', array_column($plan['steps'], 'key'));
        $this->api('DELETE', "/system/integrations/{$i['id']}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $this->api('GET', "/system/integrations/{$i['id']}", $this->operator);
        self::assertSame(404, $this->statusCode());
        self::assertFalse($this->api('GET', "/automations/{$a['id']}", $this->operator)['enabled']);
    }

    public function testTheOutboundRateLimitAndTheAutomaticSwitch(): void
    {
        $i = $this->integration('lim', ['rateLimit' => ['outboundPerMinute' => 2]]);
        $this->secret($i['id'], 'plane_api_key');
        $this->api('PATCH', "/system/integrations/{$i['id']}", $this->operator, ['enabled' => true]);
        $this->action($i['id']);
        for ($n = 0; $n < 2; ++$n) {
            $this->http->json(['name' => 'x']);
            $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '1'], 'live' => true]);
        }
        $r = $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '1'], 'live' => true]);
        self::assertSame('integration.rate_limited', $r['error']['code']);
        self::assertCount(2, $this->http->requests);
    }

    public function testFailuresSwitchTheIntegrationOffAfterTwenty(): void
    {
        $i = $this->ready();
        $this->action($i['id']);
        for ($n = 0; $n < 20; ++$n) {
            $this->http->json([], 500);
            $this->api('POST', "/system/integrations/{$i['id']}/actions/get_issue/test", $this->operator, ['input' => ['issue' => '1'], 'live' => true]);
            $this->em->clear();
            static::getContainer()->get('cache.rate_limiter')->clear();
            static::getContainer()->get('cache.app')->clear();
        }
        self::assertFalse($this->api('GET', "/system/integrations/{$i['id']}", $this->operator)['enabled']);
        self::assertContains('integration.disabled_after_failures', array_map(static fn (Event $e) => $e->getKey(), $this->em->getRepository(Event::class)->findAll()));
    }

    public function testDeliveryProcessorIgnoresAnythingButFreshDeliveries(): void
    {
        $p = $this->portal();
        $this->hook('customer_created', self::BODY, $p['secret']);
        $d = $this->em->getRepository(IntegrationDelivery::class)->findAll()[0];
        static::getContainer()->get(DeliveryProcessor::class)->process($d->id);
        self::assertCount(1, $this->eventsOf('integration.portal.customer_created'), 'a processed delivery is not processed twice');
    }
}
