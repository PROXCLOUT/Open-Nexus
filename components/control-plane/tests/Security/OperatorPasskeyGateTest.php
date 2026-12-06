<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Passkey;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** Mandatory operator passkey (HP-10): without one an operator may only enrol one; with one nothing changes; customers are never affected. */
final class OperatorPasskeyGateTest extends ApiTestCase
{
    protected function setUp(): void
    {
        $_SERVER['NEXUS_OPERATOR_PASSKEY_REQUIRED'] = $_ENV['NEXUS_OPERATOR_PASSKEY_REQUIRED'] = '1'; // the tests run with the pass off; read when the policy is created
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_SERVER['NEXUS_OPERATOR_PASSKEY_REQUIRED'] = $_ENV['NEXUS_OPERATOR_PASSKEY_REQUIRED'] = '0';
        parent::tearDown();
    }

    public function testAnOperatorWithoutAPasskeyMayOnlyEnrolOne(): void
    {
        $operator = $this->user('ops@example.test', operator: true);

        $me = $this->api('GET', '/me', $operator);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($me['security']['passkeyEnrolmentRequired']);
        foreach ([['GET', '/system/nodes'], ['GET', '/customers'], ['GET', '/system/operators'], ['GET', '/me/tokens'], ['GET', '/me/sessions']] as [$method, $path]) {
            $this->api($method, $path, $operator);
            $this->assertProblem(403, 'auth.passkey_enrolment_required', $path);
        }
        $this->api('GET', '/me/passkeys', $operator);
        self::assertSame(200, $this->statusCode(), 'the enrolment stays reachable');
        $this->api('POST', '/me/passkeys/options', $operator);
        self::assertNotSame('auth.passkey_enrolment_required', $this->lastProblem()['code'] ?? null);

        // enrolling a passkey (the whole flow through the API) lifts the restriction
        $this->authenticator($operator);
        $this->api('GET', '/system/nodes', $operator);
        self::assertSame(200, $this->statusCode());
        self::assertFalse($this->api('GET', '/me', $operator)['security']['passkeyEnrolmentRequired']);
    }

    public function testAnOperatorWhoAlreadyHasAPasskeyIsNotLockedOutAndKeepsAtLeastOne(): void
    {
        $operator = $this->user('ops@example.test', operator: true);
        $this->authenticator($operator);

        $me = $this->api('GET', '/me', $operator);
        self::assertFalse($me['security']['passkeyEnrolmentRequired']);
        $this->api('GET', '/system/nodes', $operator);
        self::assertSame(200, $this->statusCode());

        $id = $this->api('GET', '/me/passkeys', $operator)['items'][0]['id'];
        $this->api('DELETE', '/me/passkeys/'.$id, $operator);
        $this->assertProblem(409, 'auth.operator_passkey_required');
    }

    public function testCustomersAreNeverAffected(): void
    {
        $owner = $this->user('owner@example.test');
        $this->customer('Demo', $owner);
        $me = $this->api('GET', '/me', $owner);
        self::assertFalse($me['security']['passkeyEnrolmentRequired']);
        $this->api('GET', '/subscriptions', $owner);
        self::assertSame(200, $this->statusCode());
    }
}
