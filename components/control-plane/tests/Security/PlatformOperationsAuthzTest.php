<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Environment;
use App\Entity\User;
use App\Policy\Findings;
use App\Tests\ApiTestCase;

/** Operator-only platform operations per role (Administrator, Techniker, Nur lesen, custom, customer): IP lookup, software check, default page preview, webhooks, PHP plans, quarantine, finding remediation, own account. */
final class PlatformOperationsAuthzTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private User $other;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->environment = $this->environment($this->customer('Alpha', $this->owner), 'alpha');
        $this->customer('Beta', $this->other);
    }

    private function custom(string $email, array $capabilities): User
    {
        $role = $this->api('POST', '/system/operator-roles', $this->operator, ['name' => 'R '.$email, 'capabilities' => $capabilities]);
        self::assertSame(201, $this->statusCode(), json_encode($this->lastProblem()));
        $user = $this->user($email, operator: true);
        $this->api('PUT', "/system/operators/{$user->getId()}/role", $this->operator, ['roleId' => $role['id']]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));

        return $user;
    }

    /** @return array<string, mixed> the IP lookup is a GET with `x-reauth` */
    private function ip(User $as, string $query = ''): array
    {
        $token = $this->login($as);

        return $this->apiWithToken('GET', '/security/ip/203.0.113.9'.$query, $token, [], $this->reauthHeader($token));
    }

    public function testSecurityIpLookupNeedsReasonAndCapability(): void
    {
        $this->ip($this->owner, '?reason=Verdacht+auf+Angriff');
        $this->assertProblem(403, 'auth.forbidden');
        $this->ip($this->operator);
        $this->assertProblem(422, 'security.ip_reason_required');
        $detail = $this->ip($this->operator, '?reason=Verdacht+auf+Angriff');
        self::assertSame(200, $this->statusCode(), json_encode($detail));
        $custom = $this->custom('custom@example.test', ['system.read']);
        $this->ip($custom, '?reason=Verdacht+auf+Angriff');
        $this->assertProblem(403, 'auth.forbidden');
    }

    public function testSoftwareCheckWebhooksPhpPlansAndPreviewAreOperatorOnly(): void
    {
        $reader = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        foreach ([['POST', '/system/software/check'], ['GET', '/system/webhooks'], ['GET', '/system/php/plans']] as [$method, $path]) {
            $this->api($method, $path, $this->owner);
            self::assertSame(403, $this->statusCode(), 'owner '.$method.' '.$path);
        }
        $this->api('POST', '/system/software/check', $reader);
        self::assertSame(403, $this->statusCode(), 'checking for updates needs system.update');
        $this->api('POST', '/system/software/check', $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/webhooks', $reader);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/webhooks', $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/php/plans', $reader);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/php/plans', $this->operator);
        self::assertSame(200, $this->statusCode());
        $preview = function (User $as, string $name): int {
            $this->client->request('GET', '/api/v1/system/default-pages/'.$name.'/preview', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($as)]);

            return $this->statusCode();
        };
        $name = $this->api('GET', '/system/default-pages', $this->operator)['items'][0]['name'] ?? 'maintenance';
        self::assertSame(403, $preview($this->owner, $name));
        self::assertSame(200, $preview($reader, $name));
        self::assertSame(404, $preview($this->operator, 'does-not-exist'));
    }

    public function testQuarantineOfASubscriptionIsOperatorOnlyAndPlanFirst(): void
    {
        $id = $this->environment->subscriptionId();
        $body = ['reason' => 'Verdacht auf Einbruch'];
        foreach ([$this->owner, $this->other] as $customer) {
            $this->api('POST', '/subscriptions/'.$id.'/quarantine', $customer, $body);
            self::assertSame(403, $this->statusCode());
            $this->api('POST', '/subscriptions/'.$id.'/quarantine/release', $customer, ['inPlace' => true]);
            self::assertSame(403, $this->statusCode());
        }
        $reader = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        $this->api('POST', '/subscriptions/'.$id.'/quarantine', $reader, $body);
        self::assertSame(403, $this->statusCode());
        $plan = $this->api('POST', '/subscriptions/'.$id.'/quarantine', $this->operator, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertTrue($plan['destructive']);
        $this->api('POST', '/subscriptions/'.$id.'/quarantine/release', $this->operator, ['inPlace' => true]);
        $this->assertProblem(404, 'quarantine.not_found');
    }

    public function testQuarantineByFindingRemediationNeedsSecurityQuarantine(): void
    {
        $finding = static::getContainer()->get(Findings::class)->report('findings.no_critical_open', ['customerId' => $this->environment->customerId(), 'subscriptionId' => $this->environment->subscriptionId(), 'projectId' => $this->environment->projectId()], 'critical', [], [], 'warn', 'alpha');
        self::assertNotNull($finding);
        $path = '/security/findings/'.$finding->getId().'/remediate';
        $body = ['actionId' => 'cell.quarantine'];

        $manageOnly = $this->custom('manage@example.test', ['security.read', 'security.manage']);
        $this->api('POST', $path, $manageOnly, $body);
        $this->assertProblem(403, 'auth.forbidden');
        self::assertSame('security.quarantine', $this->lastProblem()['params']['capability'], 'a role that may remediate but not isolate cannot quarantine through a finding action');
        $this->api('POST', $path, $this->owner, $body);
        self::assertSame(403, $this->statusCode(), 'customers cannot quarantine either');
        $this->api('POST', $path, $this->other, $body);
        self::assertSame(404, $this->statusCode(), 'a foreign customer does not see the finding');

        $withQuarantine = $this->custom('isolate@example.test', ['security.read', 'security.manage', 'security.quarantine']);
        $plan = $this->api('POST', $path, $withQuarantine, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertTrue($plan['destructive']);
    }

    public function testTokenBoundEndpointsRejectUnknownTokens(): void
    {
        $this->api('POST', '/hooks/unknown-token');
        self::assertSame(404, $this->statusCode(), 'an inbound hook with an unknown token');
        $this->api('GET', '/downloads/unknown-token');
        self::assertSame(401, $this->statusCode(), 'one-time downloads need a signed-in user');
        $this->api('GET', '/downloads/unknown-token', $this->owner);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/downloads/unknown-token', $this->other);
        self::assertSame(404, $this->statusCode());
    }

    public function testOwnAccountEndpoints(): void
    {
        $me = $this->api('PATCH', '/me', $this->owner, ['name' => 'Neuer Name', 'locale' => 'en']);
        self::assertSame(200, $this->statusCode(), json_encode($me));
        self::assertSame('Neuer Name', $me['name']);
        $this->api('PATCH', '/me', $this->owner, ['locale' => 'xx']);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', '/me');
        self::assertSame(401, $this->statusCode(), 'anonymous');

        self::assertSame(0, $this->api('GET', '/me/passkeys', $this->owner)['total']);
        $this->api('DELETE', '/me/passkeys/unknown', $this->owner);
        $this->assertProblem(404, 'passkey.not_found');
        $this->api('GET', '/me/passkeys');
        self::assertSame(401, $this->statusCode());
        $this->api('POST', '/me/mfa/recovery-codes', $this->owner);
        $this->assertProblem(409, 'mfa.not_enabled');
        $this->api('POST', '/me/mfa/recovery-codes');
        self::assertSame(401, $this->statusCode());

        // a passkey of somebody else is never reachable, not even with its id
        $this->authenticator($this->other);
        $theirs = $this->api('GET', '/me/passkeys', $this->other)['items'][0] ?? null;
        self::assertNotNull($theirs);
        $this->api('DELETE', '/me/passkeys/'.$theirs['id'], $this->owner);
        $this->assertProblem(404, 'passkey.not_found');
        self::assertSame(1, $this->api('GET', '/me/passkeys', $this->other)['total']);
    }
}
