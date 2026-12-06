<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\System\Settings;

/** The SSH/SFTP gateway offers keys only (operator decision 2026-12-06, hardening HP-06): every password route is refused. */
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

    public function testPasswordLoginIsRefusedEverywhere(): void
    {
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'filezilla', 'passwordAuth' => true]);
        $this->assertProblem(403, 'ssh.password_auth_disabled');
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'both', 'publicKeys' => [$this->ed25519()], 'password' => 'correct horse battery staple']);
        $this->assertProblem(403, 'ssh.password_auth_disabled');
        self::assertSame([], $this->nexusd->callsOf('ssh.user.set'), 'nothing reaches nexusd');
    }

    public function testKeyOnlyLoginWorksAndSendsNoHash(): void
    {
        $created = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'keyonly', 'publicKeys' => [$this->ed25519()]]);
        self::assertSame(201, $this->statusCode(), json_encode($created));
        self::assertFalse($created['passwordAuth']);
        self::assertNull($created['generatedPassword']);
        self::assertNull($this->nexusd->callsOf('ssh.user.set')[0]['passwordHash']);
        // the setting that used to switch password logins on is not read any more
        $this->settings()->set('ssh.allowPasswordAuth', '1');
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'again', 'passwordAuth' => true]);
        $this->assertProblem(403, 'ssh.password_auth_disabled');
    }

    public function testAtLeastOneKeyIsRequired(): void
    {
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'nothing']);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'nothing', 'publicKeys' => []]);
        self::assertSame(422, $this->statusCode());
    }

    public function testSetPasswordRouteIsRefused(): void
    {
        $user = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'rotate', 'publicKeys' => [$this->ed25519()]]);
        $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->owner, []);
        $this->assertProblem(403, 'ssh.password_auth_disabled');
        $this->api('POST', $this->base().'/ssh-users/'.$user['id'].'/password', $this->other, []);
        self::assertSame(404, $this->statusCode(), 'foreign logins stay invisible');
    }
}
