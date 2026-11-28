<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AuditEvent;
use App\Entity\Environment;
use App\Entity\User;
use App\Tests\ApiTestCase;

/**
 * The deletion policy of the operator (Einstellungen → „Löschen & Bestätigung“): a reason for destructive operator actions (default on) and a
 * passkey as the re-authentication (default: password is enough). Enforced on the server; customers are not affected.
 */
final class DeletionPolicyTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->operator = $this->user('ops@example.test', true);
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 5]));
        $this->autoReason = false;
    }

    /** @return string id of a new website service */
    private function website(string $name): string
    {
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $job['resource']['id'];
    }

    /** @param array<string, mixed> $changes */
    private function policy(array $changes): void
    {
        $section = $this->api('GET', '/system/settings/deletion', $this->operator);
        self::assertSame(200, $this->statusCode(), json_encode($section));
        $this->api('PATCH', '/system/settings/deletion', $this->operator, ['version' => $section['version'], 'changes' => $changes]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
    }

    /** @return array<string, string> X-Nexus-Reauth header of a fresh passkey proof */
    private function passkeyReauth(User $user): array
    {
        $key = $this->authenticator($user);
        $token = $this->login($user);
        $options = $this->apiWithToken('POST', '/auth/reauth/passkey-options', $token);
        $reauth = $this->apiWithToken('POST', '/auth/reauth', $token, ['method' => 'passkey', 'optionsId' => $options['optionsId'], 'credential' => $key->assertion($options['publicKey']['challenge'])]);
        self::assertSame('passkey', $reauth['method'], json_encode($reauth));

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_NEXUS_REAUTH' => $reauth['reauthToken']];
    }

    /** @return list<array<string, mixed>> */
    private function audit(string $action): array
    {
        return array_values(array_filter(array_map(static fn (AuditEvent $e) => $e->toArray(), $this->em->getRepository(AuditEvent::class)->findAll()), static fn (array $e) => $e['action'] === $action));
    }

    public function testTheDefaultAsksOperatorsForAReasonOnTheConfirmingCallOnly(): void
    {
        $id = $this->website('web');
        $plan = $this->api('DELETE', "/services/{$id}", $this->operator);
        self::assertSame(200, $this->statusCode(), 'the plan needs no reason');
        self::assertSame('service.delete', $plan['action']);

        $this->api('DELETE', "/services/{$id}", $this->operator, ['confirm' => true]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('DELETE', "/services/{$id}", $this->operator, ['confirm' => true, 'reason' => 'x']);
        self::assertSame(422, $this->statusCode(), 'too short');
        self::assertSame('web', $this->api('GET', "/services/{$id}", $this->operator)['name'], 'nothing was deleted');

        $this->api('DELETE', "/services/{$id}", $this->operator, ['confirm' => true, 'reason' => 'Kunde hat gekündigt']);
        self::assertSame(202, $this->statusCode());
        $events = $this->audit('operator.destructive.requested');
        self::assertCount(1, $events);
        self::assertEquals(['operation' => 'deleteService', 'method' => 'password', 'reason' => 'Kunde hat gekündigt'], (array) $events[0]['metadata']);
    }

    public function testCustomersAreNotAskedForAReasonAndNothingIsRecorded(): void
    {
        $id = $this->website('web');
        $this->api('DELETE', "/services/{$id}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame([], $this->audit('operator.destructive.requested'));
    }

    public function testTheReasonCanBeSwitchedOffAndTheChangeIsAudited(): void
    {
        $this->policy(['requireReason' => false]);
        $changed = $this->audit('settings.section.changed');
        self::assertCount(1, $changed);
        self::assertSame(['deletion', 'requireReason'], [((array) $changed[0]['metadata'])['section'], ((array) $changed[0]['metadata'])['fields']]);

        $id = $this->website('web');
        $this->api('DELETE', "/services/{$id}", $this->operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode(), 'no reason needed any more');
        $events = $this->audit('operator.destructive.requested');
        self::assertArrayNotHasKey('reason', (array) $events[0]['metadata']);

        $other = $this->website('other');
        $this->api('DELETE', "/services/{$other}", $this->operator, ['confirm' => true, 'reason' => 'trotzdem angegeben']);
        self::assertSame(202, $this->statusCode());
        self::assertSame('trotzdem angegeben', ((array) $this->audit('operator.destructive.requested')[1]['metadata'])['reason'], 'a given reason is always recorded');
    }

    public function testThePasskeyPolicyRefusesAPasswordReauthenticationAndAcceptsAPasskey(): void
    {
        $this->authenticator($this->operator);
        $this->policy(['requireReason' => false, 'confirmMethod' => 'passkey']);
        $id = $this->website('web');
        $this->autoReauth = false;
        $operatorToken = $this->login($this->operator);

        // a password proof is no longer enough, for the plan and for the execution
        $password = $this->reauthHeader($operatorToken);
        $this->apiWithToken('DELETE', "/services/{$id}", $operatorToken, ['confirm' => true], $password);
        $this->assertProblem(403, 'auth.passkey_required');
        $this->apiWithToken('DELETE', "/services/{$id}", $operatorToken, [], $password);
        $this->assertProblem(403, 'auth.passkey_required');
        self::assertSame('web', $this->api('GET', "/services/{$id}", $this->operator)['name']);

        $proof = $this->passkeyReauth($this->operator);
        $this->client->request('DELETE', "/api/v1/services/{$id}", server: $proof + ['CONTENT_TYPE' => 'application/json'], content: json_encode(['confirm' => true]));
        self::assertSame(202, $this->statusCode(), $this->client->getResponse()->getContent());
        self::assertSame('passkey', ((array) $this->audit('operator.destructive.requested')[0]['metadata'])['method']);
    }

    public function testThePasskeyPolicyLeavesCustomersAndOtherChangesAlone(): void
    {
        $this->policy(['confirmMethod' => 'passkey']);
        $id = $this->website('web');
        $this->api('DELETE', "/services/{$id}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode(), 'the customer keeps the password proof');

        // an ordinary change of an operator with x-reauth is not a destructive action: the password proof still counts
        $section = $this->api('GET', '/system/settings/deletion', $this->operator);
        $this->api('PATCH', '/system/settings/deletion', $this->operator, ['version' => $section['version'], 'changes' => ['confirmMethod' => 'password']]);
        self::assertSame(200, $this->statusCode());
    }

    public function testPurgeNowAsksForTheReasonOnlyWhilePolicyWantsOneAndAuditsAnEmptyOneOtherwise(): void
    {
        $project = $this->environment->getProject();
        $job = $this->api('POST', "/projects/{$project->getId()}/environments", $this->owner, ['name' => 'Staging', 'kind' => 'staging', 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $path = '/environments/'.$job['resource']['id'].'/purge-now';
        $this->api('POST', $path, $this->operator, []);
        $this->assertProblem(422, 'validation.failed');

        $this->policy(['requireReason' => false]);
        $plan = $this->api('POST', $path, $this->operator, []);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('', $plan['steps'][1]['params']['reason'] ?? null);
        $this->api('POST', $path, $this->operator, ['reason' => 'x']);
        self::assertSame(422, $this->statusCode(), 'a reason that is given must still be 3 to 500 characters');
        $plan = $this->api('POST', $path, $this->operator, ['reason' => 'Aufräumen nach Test']);
        self::assertSame('Aufräumen nach Test', $plan['steps'][1]['params']['reason']);
    }

    public function testTheDialogsReadThePolicyThatAppliesToThem(): void
    {
        self::assertSame(['requireReason' => true, 'confirmMethod' => 'password', 'operator' => true], $this->api('GET', '/me/deletion-policy', $this->operator));
        self::assertSame(['requireReason' => false, 'confirmMethod' => 'password', 'operator' => false], $this->api('GET', '/me/deletion-policy', $this->owner));
        $this->policy(['requireReason' => false, 'confirmMethod' => 'passkey']);
        self::assertSame(['requireReason' => false, 'confirmMethod' => 'passkey', 'operator' => true], $this->api('GET', '/me/deletion-policy', $this->operator));
        self::assertSame(['requireReason' => false, 'confirmMethod' => 'password', 'operator' => false], $this->api('GET', '/me/deletion-policy', $this->owner));
    }

    public function testTheSectionIsDescribedByTheSchemaAndRejectsUnknownValues(): void
    {
        $schema = $this->api('GET', '/system/settings/schema', $this->operator);
        $section = array_values(array_filter($schema['sections'], static fn (array $s) => $s['id'] === 'deletion'))[0] ?? null;
        self::assertNotNull($section);
        self::assertSame(['requireReason', 'confirmMethod'], array_column($section['fields'], 'path'));
        self::assertSame(['password', 'passkey'], array_column($section['fields'][1]['options'], 'value'));
        self::assertTrue($section['fields'][0]['reauth'] ?? false);

        $read = $this->api('GET', '/system/settings/deletion', $this->operator);
        self::assertSame([true, 'password'], [$read['requireReason'], $read['confirmMethod']]);
        $this->api('PATCH', '/system/settings/deletion', $this->operator, ['version' => $read['version'], 'changes' => ['confirmMethod' => 'sms']]);
        self::assertSame(422, $this->statusCode());
    }
}
