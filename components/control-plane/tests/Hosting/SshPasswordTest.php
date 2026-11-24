<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\SshUser;
use App\System\Settings;

/** SFTP with a password (FTP programs): generated or own password, only the sha512-crypt hash leaves the control plane. */
final class SshPasswordTest extends HostingTestCase
{
    private function base(?\App\Entity\Environment $environment = null): string
    {
        return '/environments/'.($environment ?? $this->environment)->getId();
    }

    private function ed25519(): string
    {
        return 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).random_bytes(32)).' laptop';
    }

    private function settings(): Settings
    {
        return static::getContainer()->get(Settings::class);
    }

    /** Everything that is stored or sent anywhere must not contain the cleartext */
    private function assertNowhere(string $password): void
    {
        $conn = $this->em->getConnection();
        foreach (['audit_events', 'jobs', 'ssh_users', 'notifications', 'events'] as $table) {
            try {
                $rows = $conn->fetchAllAssociative('SELECT * FROM '.$table);
            } catch (\Throwable) {
                continue; // table of another name in this schema
            }
            self::assertStringNotContainsString($password, json_encode($rows, \JSON_THROW_ON_ERROR), "cleartext in table {$table}");
        }
        self::assertStringNotContainsString($password, json_encode($this->nexusd->callsOf('ssh.user.set'), \JSON_THROW_ON_ERROR), 'cleartext sent to nexusd');
    }

    public function testPasswordOnlyLoginGetsAGeneratedPasswordOnce(): void
    {
        $created = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'filezilla', 'passwordAuth' => true]);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        $password = $created['generatedPassword'];
        self::assertGreaterThanOrEqual(20, strlen($password));
        self::assertMatchesRegularExpression('/^[a-km-zA-HJ-NP-Z2-9]+$/', $password, 'readable alphabet');
        self::assertTrue($created['passwordAuth']);
        self::assertNotNull($created['passwordSetAt']);
        self::assertSame([], $created['publicKeys']);
        self::assertArrayNotHasKey('passwordHash', $created);

        $set = $this->nexusd->callsOf('ssh.user.set')[0];
        self::assertMatchesRegularExpression('/^\$6\$rounds=656000\$[.\/0-9A-Za-z]{16}\$[.\/0-9A-Za-z]{86}$/', $set['passwordHash']);
        self::assertTrue(hash_equals($set['passwordHash'], crypt($password, $set['passwordHash'])), 'the hash belongs to the returned password');
        self::assertSame([], $set['publicKeys']);

        $again = $this->api('GET', $this->base().'/ssh-users/'.$created['id'], $this->owner);
        self::assertTrue($again['passwordAuth']);
        self::assertStringNotContainsString($password, json_encode($again));
        self::assertArrayNotHasKey('generatedPassword', $again);
        self::assertStringNotContainsString($password, json_encode($this->api('GET', $this->base().'/ssh-users', $this->owner)));
        $this->assertNowhere($password);
    }

    public function testOwnPasswordKeysAndPasswordTogether(): void
    {
        $own = 'correct horse battery staple';
        $created = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'both', 'publicKeys' => [$this->ed25519()], 'password' => $own]);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertNull($created['generatedPassword'], 'an own password is never echoed');
        self::assertTrue($created['passwordAuth']);
        self::assertCount(1, $created['publicKeys']);
        $set = $this->nexusd->callsOf('ssh.user.set')[0];
        self::assertTrue(hash_equals($set['passwordHash'], crypt($own, $set['passwordHash'])));
        $this->assertNowhere($own);

        // a key-only login sends no hash
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'keyonly', 'publicKeys' => [$this->ed25519()]]);
        self::assertNull($this->nexusd->callsOf('ssh.user.set')[1]['passwordHash']);
        // later changes (keys) keep the hash
        $this->api('PATCH', $this->base().'/ssh-users/'.$created['id'], $this->owner, ['shell' => false, 'publicKeys' => [$this->ed25519()]]);
        $last = array_values(array_filter($this->nexusd->callsOf('ssh.user.set'), static fn (array $c) => $c['username'] === 'both'));
        self::assertSame($set['passwordHash'], end($last)['passwordHash']);
    }

    public function testRulesAtLeastOneWayInMinLengthAndSwitch(): void
    {
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'nothing']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'nothing', 'passwordAuth' => false, 'publicKeys' => []]);
        self::assertSame(422, $this->statusCode());

        $short = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'short', 'password' => 'tooshort']);
        $this->assertProblem(422, 'validation.failed');
        self::assertSame('password', $short['params']['field']);
        $this->settings()->set('ssh.passwordMinLength', '24');
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'short', 'password' => str_repeat('a', 20)]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'short', 'password' => str_repeat('a', 129)]);
        $this->assertProblem(422, 'validation.failed');

        $this->settings()->set('ssh.allowPasswordAuth', '0');
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'nopw', 'passwordAuth' => true]);
        $this->assertProblem(403, 'ssh.password_auth_disabled');
        $ok = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'keys', 'publicKeys' => [$this->ed25519()]]);
        self::assertSame(201, $this->statusCode(), 'keys still work');
        $this->api('POST', $this->base().'/ssh-users/'.$ok['id'].'/password', $this->owner, []);
        $this->assertProblem(403, 'ssh.password_auth_disabled');
    }

    public function testSetPasswordRotatesNeedsReauthAndIsAudited(): void
    {
        $user = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'rotate', 'publicKeys' => [$this->ed25519()]]);
        self::assertFalse($user['passwordAuth']);

        $this->autoReauth = false;
        $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->owner, []);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;

        $first = $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->owner, []);
        self::assertSame(200, $this->statusCode(), json_encode($first));
        self::assertGreaterThanOrEqual(20, strlen($first['generatedPassword']));
        self::assertNotNull($first['passwordSetAt']);
        $second = $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->owner, []);
        self::assertNotSame($first['generatedPassword'], $second['generatedPassword']);

        $own = 'my own long password 123';
        $third = $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->owner, ['password' => $own]);
        self::assertSame([200, null], [$this->statusCode(), $third['generatedPassword']]);
        $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->owner, ['password' => 'short']);
        $this->assertProblem(422, 'validation.failed');

        $sets = $this->nexusd->callsOf('ssh.user.set');
        $hash = end($sets)['passwordHash'];
        self::assertTrue(hash_equals($hash, crypt($own, $hash)));
        self::assertNotSame($sets[1]['passwordHash'], $sets[2]['passwordHash']);
        self::assertTrue($this->em->find(SshUser::class, $user['id'])->hasPasswordAuth());
        foreach ([$first['generatedPassword'], $second['generatedPassword'], $own] as $password) {
            $this->assertNowhere($password);
        }
        $audit = json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM audit_events'));
        self::assertStringContainsString('ssh.password_set', $audit);
    }

    public function testNoCrossCustomerAccess(): void
    {
        $user = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'mine', 'passwordAuth' => true]);
        $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->other, []);
        self::assertSame(404, $this->statusCode());
        // an own environment does not know the foreign login
        $this->api('POST', $this->base($this->foreign).'/ssh-users/'.$user['id'].'/password', $this->other, []);
        self::assertSame(404, $this->statusCode());
        self::assertCount(1, $this->nexusd->callsOf('ssh.user.set'));
    }
}
