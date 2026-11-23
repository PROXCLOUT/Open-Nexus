<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Auth\Totp;
use App\Auth\WebAuthn;
use App\Entity\Passkey;
use App\Security\ReauthTokens;
use App\Tests\ApiTestCase;
use App\Tests\Support\TestAuthenticator;

/** Sessions, login history, TOTP (RFC 6238 vectors), recovery codes, passkeys (ES256, EdDSA), the MFA step, re-authentication, personal API tokens. */
final class SignInTest extends ApiTestCase
{
    public function testTotpMatchesTheRfc6238Vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
            self::assertSame($code, Totp::code($secret, Totp::step($time)), "T={$time}");
        }
        // window of one step either side, a used step is refused, a wrong code too
        self::assertSame(Totp::step(1111111109), Totp::verify($secret, '081804', 1111111109 + 25));
        self::assertNull(Totp::verify($secret, '081804', 1111111109 + 95), 'outside the window');
        self::assertNull(Totp::verify($secret, '081804', 1111111109, 1, Totp::step(1111111109)), 'replay of the same step');
        self::assertNull(Totp::verify($secret, '000000', 1111111109));
    }

    public function testTotpEnrollmentMfaLoginRecoveryAndReplayProtection(): void
    {
        $user = $this->user('mfa@example.test');
        $session = $this->login($user); // sessions made before the second factor stay valid
        $enrollment = $this->apiWithToken('POST', '/me/mfa/totp', $session);
        self::assertSame(200, $this->statusCode());
        self::assertStringStartsWith('otpauth://totp/', $enrollment['otpauthUri']);
        self::assertFalse($this->apiWithToken('GET', '/me/mfa', $session)['totp']['enabled'], 'not active before the first valid code');

        $this->apiWithToken('POST', '/me/mfa/totp/verify', $session, ['enrollmentId' => $enrollment['enrollmentId'], 'code' => '000000']);
        self::assertSame(401, $this->statusCode());
        $step = Totp::step(time());
        $enabled = $this->apiWithToken('POST', '/me/mfa/totp/verify', $session, ['enrollmentId' => $enrollment['enrollmentId'], 'code' => Totp::code($enrollment['secret'], $step)]);
        self::assertTrue($enabled['enabled']);
        self::assertCount(10, $enabled['recoveryCodes']['codes']);
        $this->apiWithToken('POST', '/me/mfa/totp', $session);
        $this->assertProblem(409, 'mfa.already_enabled');

        // login: password alone gives a challenge, no token
        $challenge = $this->rawApi('POST', '/auth/login', ['email' => 'mfa@example.test', 'password' => 'pw']);
        self::assertTrue($challenge['mfaRequired']);
        self::assertArrayNotHasKey('token', $challenge);
        self::assertContains('totp', $challenge['methods']);
        // the code of the enrollment step was used: a replay is refused
        $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $challenge['challengeId'], 'method' => 'totp', 'code' => Totp::code($enrollment['secret'], $step)]);
        self::assertSame(401, $this->statusCode());
        $next = Totp::code($enrollment['secret'], $step + 1);
        $token = $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $challenge['challengeId'], 'method' => 'totp', 'code' => $next]);
        self::assertSame(200, $this->statusCode(), json_encode($token));
        self::assertArrayHasKey('token', $token);
        $sessions = $this->apiWithToken('GET', '/me/sessions', $token['token'])['items'];
        self::assertCount(1, array_filter($sessions, static fn (array $s) => $s['current'] && $s['mfa']));

        // a recovery code works once
        $code = $enabled['recoveryCodes']['codes'][0];
        $challenge = $this->rawApi('POST', '/auth/login', ['email' => 'mfa@example.test', 'password' => 'pw']);
        $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $challenge['challengeId'], 'method' => 'recovery', 'code' => $code]);
        self::assertSame(200, $this->statusCode());
        $challenge = $this->rawApi('POST', '/auth/login', ['email' => 'mfa@example.test', 'password' => 'pw']);
        $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $challenge['challengeId'], 'method' => 'recovery', 'code' => $code]);
        self::assertSame(401, $this->statusCode(), 'consumed');
        self::assertSame(9, $this->apiWithToken('GET', '/me/mfa', $session)['recoveryCodesRemaining']);

        // the failed MFA step is in the history; a challenge dies after five wrong answers
        self::assertContains('mfa_failed', array_column($this->apiWithToken('GET', '/me/login-history', $session)['items'], 'result'));
        static::getContainer()->get('cache.rate_limiter')->clear();
        $challenge = $this->rawApi('POST', '/auth/login', ['email' => 'mfa@example.test', 'password' => 'pw']);
        for ($i = 0; $i < 5; ++$i) {
            static::getContainer()->get('cache.rate_limiter')->clear();
            $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $challenge['challengeId'], 'method' => 'totp', 'code' => '111111']);
        }
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $challenge['challengeId'], 'method' => 'totp', 'code' => Totp::code($enrollment['secret'], $step + 2)]);
        self::assertSame(401, $this->statusCode(), 'the challenge is gone after five failures, even with a right code');

        // a re-authentication is needed to switch TOTP off, and a passkey or TOTP must remain when MFA is required
        $this->apiWithToken('DELETE', '/me/mfa/totp', $session);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->apiWithToken('DELETE', '/me/mfa/totp', $session, [], $this->reauthHeader($session));
        self::assertSame(204, $this->statusCode());
        self::assertFalse($this->apiWithToken('GET', '/me/mfa', $session)['totp']['enabled']);
    }

    public function testPasskeysRegisterAndSignInWithEs256AndEdDsa(): void
    {
        foreach ([WebAuthn::ES256, WebAuthn::EDDSA] as $alg) {
            $user = $this->user("pk{$alg}@example.test");
            $key = $this->authenticator($user, $alg);
            self::assertSame(1, $this->api('GET', '/me/mfa', $user)['passkeys']);

            $options = $this->rawApi('POST', '/auth/passkey/options', ['email' => $user->getEmail()]);
            self::assertSame($key->credentialId, $options['publicKey']['allowCredentials'][0]['id']);
            $login = $this->rawApi('POST', '/auth/passkey/verify', ['optionsId' => $options['optionsId'], 'credential' => $key->assertion($options['publicKey']['challenge'])]);
            self::assertSame(200, $this->statusCode(), json_encode($login));
            self::assertTrue($this->apiWithToken('GET', '/me/sessions', $login['token'])['items'][0]['mfa'], 'a passkey with user verification is both factors');
            // options are single use
            $this->rawApi('POST', '/auth/passkey/verify', ['optionsId' => $options['optionsId'], 'credential' => $key->assertion($options['publicKey']['challenge'])]);
            self::assertSame(401, $this->statusCode());
        }
    }

    public function testWrongOriginRpIdChallengeAndClonedKeysAreRejected(): void
    {
        $user = $this->user('pkbad@example.test');
        $key = $this->authenticator($user);
        $attempt = function (array $override, ?string $challenge = null) use ($key): int {
            static::getContainer()->get('cache.rate_limiter')->clear(); // eight failures in a row would trip the limit; that is tested elsewhere
            $options = $this->rawApi('POST', '/auth/passkey/options', ['email' => 'pkbad@example.test']);
            $this->rawApi('POST', '/auth/passkey/verify', ['optionsId' => $options['optionsId'], 'credential' => $key->assertion($challenge ?? $options['publicKey']['challenge'], $override)]);

            return $this->statusCode();
        };
        self::assertSame(401, $attempt(['origin' => 'https://evil.example']), 'origin');
        self::assertSame(401, $attempt(['rpId' => 'evil.example']), 'rpIdHash');
        self::assertSame(401, $attempt([], WebAuthn::b64(random_bytes(32))), 'challenge');
        self::assertSame(401, $attempt(['flags' => 0x01]), 'user verification missing');
        self::assertSame(401, $attempt(['type' => 'webauthn.create']), 'wrong ceremony');
        self::assertSame(200, $attempt(['counter' => 50]), 'a rising counter is fine');
        self::assertSame(401, $attempt(['counter' => 40]), 'a counter that went back hints at a cloned key');
        self::assertSame(401, $attempt(['counter' => 50]), 'an equal counter too');
        // a stranger's address looks like a known one (no account enumeration)
        $unknown = $this->rawApi('POST', '/auth/passkey/options', ['email' => 'nobody@example.test']);
        $known = $this->rawApi('POST', '/auth/passkey/options', ['email' => 'pkbad@example.test']);
        self::assertSame(array_keys($known['publicKey']), array_keys($unknown['publicKey']));
        self::assertCount(1, $unknown['publicKey']['allowCredentials']);
        // the stored counter follows
        self::assertSame(50, $this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => $key->credentialId])->getSignCount());
    }

    public function testRegistrationRefusesAttestationsAndOriginsItDoesNotKnow(): void
    {
        $user = $this->user('reg@example.test');
        $session = $this->login($user);
        $key = TestAuthenticator::make($this->webauthn());
        $options = $this->apiWithToken('POST', '/me/passkeys/options', $session, [], $this->reauthHeader($session));
        self::assertSame('none', $options['publicKey']['attestation']);
        self::assertContains(-7, array_column($options['publicKey']['pubKeyCredParams'], 'alg'));
        $this->apiWithToken('POST', '/me/passkeys', $session, ['optionsId' => $options['optionsId'], 'name' => 'x', 'credential' => $key->registrationResponse($options['publicKey']['challenge'], origin: 'https://evil.example')]);
        $this->assertProblem(422, 'passkey.invalid');
        $options = $this->apiWithToken('POST', '/me/passkeys/options', $session, [], $this->reauthHeader($session));
        $this->apiWithToken('POST', '/me/passkeys', $session, ['optionsId' => $options['optionsId'], 'name' => 'x', 'credential' => $key->registrationResponse($options['publicKey']['challenge'], rpId: 'evil.example')]);
        $this->assertProblem(422, 'passkey.invalid');
        $options = $this->apiWithToken('POST', '/me/passkeys/options', $session, [], $this->reauthHeader($session));
        $this->apiWithToken('POST', '/me/passkeys', $session, ['optionsId' => $options['optionsId'], 'name' => 'ok', 'credential' => $key->registrationResponse($options['publicKey']['challenge'])]);
        self::assertSame(201, $this->statusCode());
        $this->apiWithToken('POST', '/me/passkeys', $session, ['optionsId' => $options['optionsId'], 'name' => 'again', 'credential' => $key->registrationResponse($options['publicKey']['challenge'])]);
        $this->assertProblem(401, 'auth.challenge_invalid');
        // another person cannot use the options
        $other = $this->user('other@example.test');
        $options = $this->apiWithToken('POST', '/me/passkeys/options', $session, [], $this->reauthHeader($session));
        $this->api('POST', '/me/passkeys', $other, ['optionsId' => $options['optionsId'], 'name' => 'x', 'credential' => TestAuthenticator::make($this->webauthn())->registrationResponse($options['publicKey']['challenge'])]);
        $this->assertProblem(401, 'auth.challenge_invalid');
    }

    public function testSessionsAreListedAndRevoked(): void
    {
        $user = $this->user('sessions@example.test');
        $first = $this->login($user);
        $second = $this->login($user);
        $list = $this->apiWithToken('GET', '/me/sessions', $first)['items'];
        self::assertCount(2, $list);
        self::assertCount(1, array_filter($list, static fn (array $s) => $s['current']));
        $other = array_values(array_filter($list, static fn (array $s) => !$s['current']))[0];
        $this->apiWithToken('DELETE', '/me/sessions/'.$other['id'], $first);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', '/me', $second);
        self::assertSame(401, $this->statusCode(), 'a revoked session is dead at once');
        $this->apiWithToken('DELETE', '/me/sessions/'.$other['id'], $first);
        $this->assertProblem(404, 'session.not_found');

        $third = $this->login($user);
        $this->apiWithToken('POST', '/me/sessions/revoke-others', $first);
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['revoked']);
        $this->apiWithToken('GET', '/me', $third);
        self::assertSame(401, $this->statusCode());
        $this->apiWithToken('GET', '/me', $first);
        self::assertSame(200, $this->statusCode());

        // another person's session id is not found
        $stranger = $this->user('stranger@example.test');
        $this->api('DELETE', '/me/sessions/'.$other['id'], $stranger);
        $this->assertProblem(404, 'session.not_found');
        // logout ends the session
        $this->apiWithToken('POST', '/auth/logout', $first);
        $this->apiWithToken('GET', '/me', $first);
        self::assertSame(401, $this->statusCode());
    }

    public function testLoginHistoryRecordsSuccessAndFailures(): void
    {
        $user = $this->user('history@example.test');
        $this->rawApi('POST', '/auth/login', ['email' => 'history@example.test', 'password' => 'wrong']);
        $this->rawApi('POST', '/auth/login', ['email' => 'history@example.test', 'password' => 'pw'], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/120.0']);
        $items = $this->items('/me/login-history', $user);
        self::assertContains('failed', array_column($items, 'result'));
        self::assertContains('success', array_column($items, 'result'));
        $success = array_values(array_filter($items, static fn (array $i) => $i['result'] === 'success'));
        self::assertSame('Firefox', array_values(array_filter(array_column($success, 'device'), static fn (array $d) => ($d['browser'] ?? null) === 'Firefox'))[0]['browser']);
        self::assertSame('auth.invalid_credentials', array_values(array_filter($items, static fn (array $i) => $i['result'] === 'failed'))[0]['reason']);
        $failedOnly = $this->items('/me/login-history?result=failed', $user);
        self::assertSame(['failed'], array_unique(array_column($failedOnly, 'result')));
        // only one's own history
        $other = $this->user('history2@example.test');
        self::assertSame([], array_filter($this->items('/me/login-history', $other), static fn (array $i) => $i['result'] === 'failed'));
    }

    public function testReauthIsRequiredAcceptedAndExpires(): void
    {
        $owner = $this->user('reauth@example.test');
        $customer = $this->customer('Reauth GmbH', $owner);
        $subscription = $this->subscription($customer, 'Shop');
        $token = $this->login($owner);
        $path = '/subscriptions/'.$subscription->getId().'/security-settings';
        $body = ['sessionMaxAgeHours' => 12];

        $this->apiWithToken('PUT', $path, $token, $body);
        $this->assertProblem(403, 'auth.reauth_required');

        $reauth = $this->apiWithToken('POST', '/auth/reauth', $token, ['method' => 'password', 'password' => 'nope']);
        self::assertSame(401, $this->statusCode());
        $reauth = $this->apiWithToken('POST', '/auth/reauth', $token, ['method' => 'password', 'password' => 'pw']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('password', $reauth['method']);
        $header = ['HTTP_X_NEXUS_REAUTH' => $reauth['reauthToken']];
        $this->apiWithToken('PUT', $path, $token, $body, $header);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $this->apiWithToken('PUT', $path, $token, $body, $header);
        self::assertSame(200, $this->statusCode(), 'usable repeatedly while valid');

        // bound to the session: the same token on another session of the same person is refused
        $other = $this->login($owner);
        $this->apiWithToken('PUT', $path, $other, $body, $header);
        $this->assertProblem(403, 'auth.reauth_required');
        // bound to the person
        $someone = $this->user('someone@example.test');
        $this->apiWithToken('PUT', $path, $this->login($someone), $body, $header);
        self::assertSame(403, $this->statusCode());
        // expired and tampered tokens
        $tokens = static::getContainer()->get(ReauthTokens::class);
        $session = $this->apiWithToken('GET', '/me/sessions', $token)['items'];
        $sessionId = array_values(array_filter($session, static fn (array $s) => $s['current']))[0]['id'];
        $old = $tokens->issue($owner->getId(), $sessionId, 'password', new \DateTimeImmutable('-6 minutes'));
        $this->apiWithToken('PUT', $path, $token, $body, ['HTTP_X_NEXUS_REAUTH' => $old['token']]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->apiWithToken('PUT', $path, $token, $body, ['HTTP_X_NEXUS_REAUTH' => $reauth['reauthToken'].'x']);
        self::assertSame(403, $this->statusCode());
        self::assertGreaterThan(time(), strtotime($reauth['expiresAt']));
        self::assertLessThanOrEqual(time() + 300, strtotime($reauth['expiresAt']));
    }

    public function testReauthWithTotpAndPasskey(): void
    {
        $user = $this->user('reauth2@example.test');
        $key = $this->authenticator($user);
        $token = $this->login($user);
        $options = $this->apiWithToken('POST', '/auth/reauth/passkey-options', $token);
        self::assertSame($key->credentialId, $options['publicKey']['allowCredentials'][0]['id']);
        $reauth = $this->apiWithToken('POST', '/auth/reauth', $token, ['method' => 'passkey', 'optionsId' => $options['optionsId'], 'credential' => $key->assertion($options['publicKey']['challenge'])]);
        self::assertSame(200, $this->statusCode(), json_encode($reauth));
        self::assertSame('passkey', $reauth['method']);
        // options of another session do not work
        $options = $this->apiWithToken('POST', '/auth/reauth/passkey-options', $token);
        $this->apiWithToken('POST', '/auth/reauth', $this->login($user), ['method' => 'passkey', 'optionsId' => $options['optionsId'], 'credential' => $key->assertion($options['publicKey']['challenge'])]);
        self::assertSame(401, $this->statusCode());
    }

    public function testPersonalTokensAreBoundToCapabilitiesScopeAndExpiry(): void
    {
        $owner = $this->user('tokens@example.test');
        $customer = $this->customer('Token GmbH', $owner);
        $subscription = $this->subscription($customer, 'Shop');
        $other = $this->subscription($customer, 'Other');
        $project = $this->project($subscription, 'web');
        $otherProject = $this->project($other, 'other');
        $developer = $this->user('dev@example.test');
        $this->member($developer, $subscription, \App\Security\Role::Developer);

        // never more than the owner's own capabilities
        $this->api('POST', '/me/tokens', $developer, ['name' => 'x', 'capabilities' => ['project.delete'], 'subscriptionId' => $subscription->getId()]);
        $this->assertProblem(422, 'token.capability_not_held');
        $this->api('POST', '/me/tokens', $developer, ['name' => 'x', 'capabilities' => ['nonsense.cap']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/me/tokens', $owner, ['name' => 'x', 'capabilities' => ['project.read'], 'expiresInDays' => 91]);
        $this->assertProblem(422, 'validation.failed');
        // reauth is needed to create one
        $this->autoReauth = false;
        $this->api('POST', '/me/tokens', $owner, ['name' => 'x', 'capabilities' => ['project.read']]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;

        $created = $this->api('POST', '/me/tokens', $owner, ['name' => 'CLI', 'capabilities' => ['project.read', 'subscription.read'], 'subscriptionId' => $subscription->getId(), 'expiresInDays' => 7]);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertStringStartsWith('nxp_', $created['token']);
        self::assertSame(substr($created['token'], 0, 12), $created['prefix']);
        self::assertGreaterThan(time() + 6 * 86400, strtotime($created['expiresAt']));
        self::assertLessThan(time() + 8 * 86400, strtotime($created['expiresAt']));

        $token = $created['token'];
        $projects = $this->apiWithToken('GET', '/projects', $token)['items'];
        self::assertSame([$project->getId()], array_column($projects, 'id'), 'only the scope');
        $this->apiWithToken('GET', '/projects/'.$otherProject->getId(), $token);
        self::assertSame(404, $this->statusCode());
        // a capability outside the subset: refused although the owner has it
        $this->apiWithToken('POST', "/subscriptions/{$subscription->getId()}/projects", $token, ['name' => 'New']);
        self::assertSame(403, $this->statusCode());
        $this->apiWithToken('PATCH', '/projects/'.$project->getId(), $token, ['name' => 'Renamed']);
        self::assertSame(403, $this->statusCode());
        // the token never sees the sessions or tokens of its owner as writable account security
        $listed = $this->api('GET', '/me/tokens', $owner)['items'];
        self::assertSame(['CLI'], array_column($listed, 'name'));
        self::assertArrayNotHasKey('token', $listed[0]);
        self::assertSame('active', $listed[0]['status']);

        // revoke: dead at once
        $this->api('DELETE', '/me/tokens/'.$created['id'], $owner);
        self::assertSame(204, $this->statusCode());
        $this->apiWithToken('GET', '/projects', $token);
        self::assertSame(401, $this->statusCode());
        self::assertSame('revoked', $this->api('GET', '/me/tokens', $owner)['items'][0]['status']);
        // expiry
        $short = $this->api('POST', '/me/tokens', $owner, ['name' => 'short', 'capabilities' => ['project.read']]);
        $this->em->getConnection()->executeStatement('UPDATE api_tokens SET expires_at = ? WHERE id = ?', [(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $short['id']]);
        $this->apiWithToken('GET', '/projects', $short['token']);
        self::assertSame(401, $this->statusCode(), 'expired');
        // one cannot see another person's tokens
        $this->api('DELETE', '/me/tokens/'.$short['id'], $developer);
        $this->assertProblem(404, 'token.not_found');
    }

    public function testMfaPolicyAndIpAllowListFollowTheTier(): void
    {
        $owner = $this->user('policy@example.test');
        $customer = $this->customer('Policy GmbH', $owner);
        $subscription = $this->subscription($customer, 'Shop');
        $subscription->getPlan()->replace('Pro', $subscription->getPlan()->getLimits(), \App\Entity\Isolation::Standard, false, null, null, 'professional');
        $this->em->flush();
        $path = '/subscriptions/'.$subscription->getId().'/security-settings';

        $settings = $this->api('GET', $path, $owner);
        self::assertSame(['professional', 'admins', 168], [$settings['securityTier'], $settings['mfaRequirement'], $settings['sessionMaxAgeHours']]);
        self::assertTrue($this->api('GET', '/me/mfa', $owner)['required']);
        self::assertSame('tier', $this->api('GET', '/me/mfa', $owner)['requiredBy']);
        self::assertTrue($this->api('GET', '/me', $owner)['security']['mfaRequired']);
        // only stricter than the tier
        $this->api('PUT', $path, $owner, ['mfaRequirement' => 'none']);
        $this->assertProblem(409, 'security.loosening_forbidden');
        $this->api('PUT', $path, $owner, ['sessionMaxAgeHours' => 500]);
        $this->assertProblem(409, 'security.loosening_forbidden');
        $this->api('PUT', $path, $owner, ['mfaRequirement' => 'all', 'sessionMaxAgeHours' => 12]);
        self::assertSame(200, $this->statusCode());
        // the session of the person follows the setting
        $session = $this->apiWithToken('GET', '/me/sessions', $this->login($owner))['items'][0];
        self::assertLessThan(time() + 13 * 3600, strtotime($session['expiresAt']));
        // an allow list that would lock the caller out is refused; the caller's own address is fine
        $this->api('PUT', $path, $owner, ['ipAllowlist' => ['203.0.113.0/24']]);
        $this->assertProblem(422, 'security.ip_lockout');
        $this->api('PUT', $path, $owner, ['ipAllowlist' => ['not an address']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PUT', $path, $owner, ['ipAllowlist' => ['127.0.0.1']]);
        self::assertSame(200, $this->statusCode());
        $this->client->request('POST', '/api/v1/auth/login', server: ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '198.51.100.7'], content: json_encode(['email' => 'policy@example.test', 'password' => 'pw']));
        self::assertSame(403, $this->statusCode());
        self::assertSame('auth.ip_not_allowed', json_decode($this->client->getResponse()->getContent(), true)['code']);
        self::assertContains('blocked', array_column($this->items('/me/login-history', $owner), 'result'));
        // a standard subscription has no allow list
        $standard = $this->subscription($customer, 'Standard');
        $this->api('PUT', '/subscriptions/'.$standard->getId().'/security-settings', $owner, ['ipAllowlist' => ['127.0.0.1']]);
        $this->assertProblem(422, 'security.tier_required');
        // customers of another account cannot read or change them
        $stranger = $this->user('stranger2@example.test');
        $this->api('GET', $path, $stranger);
        self::assertSame(403, $this->statusCode(), 'no right anywhere: refused before the resource is looked at');
        $boss = $this->user('boss@example.test');
        $this->customer('Other GmbH', $boss);
        $this->api('GET', $path, $boss);
        self::assertSame(404, $this->statusCode(), 'rights elsewhere, but the subscription is invisible');
    }
}
