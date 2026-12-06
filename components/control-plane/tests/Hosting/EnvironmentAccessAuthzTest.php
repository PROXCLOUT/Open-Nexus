<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\User;
use App\Security\Role;

/**
 * Cron, SSH users, files and terminal of an environment: for each operation the owner succeeds, another customer gets 404 and an editor
 * (`cron.read`, `files.*`, but no `cron.manage`, `ssh.*`, `terminal.use`) gets 403 where the capability is missing. Literal paths, one flow per area.
 */
final class EnvironmentAccessAuthzTest extends HostingTestCase
{
    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editor = $this->user('editor@example.test');
        $this->member($this->editor, $this->subscription, Role::Editor);
    }

    private function env(): string
    {
        return '/environments/'.$this->environment->getId();
    }

    private function key(): string
    {
        return 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).random_bytes(32)).' laptop';
    }

    public function testCronOperations(): void
    {
        $env = '/environments/'.$this->environment->getId();
        $job = $this->api('POST', $env.'/cron-jobs', $this->owner, ['name' => 'Nightly', 'schedule' => '0 3 * * 1', 'command' => 'true']);
        self::assertSame(201, $this->statusCode(), json_encode($job));
        self::assertSame(1, $this->api('GET', $env.'/cron-jobs', $this->owner)['total']);
        $put = $this->api('PUT', $env.'/cron-jobs/'.$job['id'], $this->owner, ['name' => 'Nightly', 'schedule' => '0 4 * * 1', 'command' => 'echo ok']);
        self::assertSame(200, $this->statusCode(), json_encode($put));
        $this->api('POST', $env.'/cron-jobs/'.$job['id'].'/run', $this->owner);
        self::assertContains($this->statusCode(), [200, 202]);
        self::assertSame(1, $this->api('GET', $env.'/cron-jobs/'.$job['id'].'/runs', $this->owner)['total']);

        // an editor may read, but not change or run
        $this->api('GET', $env.'/cron-jobs', $this->editor);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', $env.'/cron-jobs/'.$job['id'].'/runs', $this->editor);
        self::assertSame(200, $this->statusCode());
        foreach ([['POST', '/cron-jobs'], ['PUT', '/cron-jobs/'.$job['id']], ['DELETE', '/cron-jobs/'.$job['id']], ['POST', '/cron-jobs/'.$job['id'].'/run']] as [$method, $path]) {
            $this->api($method, $env.$path, $this->editor, ['name' => 'x', 'schedule' => '0 4 * * 1', 'command' => 'rm -rf x']);
            self::assertSame(403, $this->statusCode(), $method.' '.$path);
        }
        // a foreign customer sees nothing
        foreach ([['GET', '/cron-jobs'], ['POST', '/cron-jobs'], ['PUT', '/cron-jobs/'.$job['id']], ['DELETE', '/cron-jobs/'.$job['id']], ['POST', '/cron-jobs/'.$job['id'].'/run'], ['GET', '/cron-jobs/'.$job['id'].'/runs']] as [$method, $path]) {
            $this->api($method, $env.$path, $this->other, ['name' => 'x', 'schedule' => '0 4 * * 1', 'command' => 'true']);
            self::assertSame(404, $this->statusCode(), $method.' '.$path);
        }
        self::assertCount(1, $this->nexusd->hosting->cron[$this->environment->cellId()], 'the crontab was not touched');

        $this->api('DELETE', $env.'/cron-jobs/'.$job['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
    }

    public function testSshOperations(): void
    {
        $env = '/environments/'.$this->environment->getId();
        $this->api('GET', $env.'/ssh', $this->owner);
        self::assertSame(200, $this->statusCode());
        $user = $this->api('POST', $env.'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$this->key()]]);
        self::assertSame(201, $this->statusCode(), json_encode($user));
        self::assertSame(1, $this->api('GET', $env.'/ssh-users', $this->owner)['total']);
        self::assertSame('deploy', $this->api('GET', $env.'/ssh-users/'.$user['id'], $this->owner)['username']);
        $patched = $this->api('PATCH', $env.'/ssh-users/'.$user['id'], $this->owner, ['publicKeys' => [$this->key()]]);
        self::assertSame(200, $this->statusCode(), json_encode($patched));
        $pw = $this->api('POST', $env.'/ssh-users/'.$user['id'].'/password', $this->owner, ['passwordAuth' => true]);
        self::assertSame(403, $this->statusCode(), json_encode($pw)); // keys only since 2026-12-06 (HP-06)

        // SSH belongs to owners, admins and developers
        $calls = [['GET', '/ssh'], ['GET', '/ssh-users'], ['POST', '/ssh-users'], ['GET', '/ssh-users/'.$user['id']], ['PATCH', '/ssh-users/'.$user['id']], ['POST', '/ssh-users/'.$user['id'].'/password'], ['DELETE', '/ssh-users/'.$user['id']]];
        foreach ($calls as [$method, $path]) {
            $this->api($method, $env.$path, $this->editor, ['username' => 'evil', 'publicKeys' => [$this->key()], 'confirm' => true]);
            self::assertSame(403, $this->statusCode(), 'editor '.$method.' '.$path);
            $this->api($method, $env.$path, $this->other, ['username' => 'evil', 'publicKeys' => [$this->key()], 'confirm' => true]);
            self::assertSame(404, $this->statusCode(), 'other '.$method.' '.$path);
        }
        self::assertSame(1, $this->api('GET', $env.'/ssh-users', $this->owner)['total'], 'no user was added or removed');

        $this->api('DELETE', $env.'/ssh-users/'.$user['id'], $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202, 204]);
    }

    public function testFilesOperations(): void
    {
        $env = '/environments/'.$this->environment->getId();
        $cell = $this->environment->cellId();
        $this->nexusd->hosting->put($cell, null, '/index.html', '<h1>geheim</h1>');
        $list = $this->api('GET', $env.'/files?path=/', $this->owner);
        self::assertSame(['index.html'], array_column($list['entries'], 'name'));
        $file = $this->api('GET', $env.'/files/content?path=/index.html', $this->owner);
        self::assertSame('<h1>geheim</h1>', $file['content']);
        $this->api('PUT', $env.'/files/content', $this->owner, ['path' => '/index.html', 'content' => '<h1>neu</h1>', 'expectedMtime' => $file['mtime']]);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $env.'/files/download', $this->owner, ['path' => '/index.html']);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $env.'/files/ops', $this->owner, ['op' => 'mkdir', 'paths' => ['/dir']]);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $env.'/files/upload-link', $this->owner, ['path' => '/', 'name' => 'a.bin']);
        self::assertSame(409, $this->statusCode(), 'no stream relay in the test: the client falls back to the multipart upload');

        // an editor works with files; a foreign customer reaches nothing, not even by guessing paths
        $this->api('GET', $env.'/files/content?path=/index.html', $this->editor);
        self::assertSame(200, $this->statusCode());
        $this->api('PUT', $env.'/files/content', $this->editor, ['path' => '/editor.txt', 'content' => 'x', 'expectedMtime' => null]);
        self::assertSame(200, $this->statusCode());
        foreach ([['GET', '/files?path=/'], ['GET', '/files/content?path=/index.html'], ['PUT', '/files/content'], ['POST', '/files/download'], ['POST', '/files/ops'], ['POST', '/files/upload-link'], ['POST', '/files/upload']] as [$method, $path]) {
            $this->api($method, $env.$path, $this->other, ['path' => '/index.html', 'content' => 'x', 'expectedMtime' => null, 'op' => 'delete', 'paths' => ['/index.html'], 'name' => 'a.bin', 'confirm' => true]);
            self::assertSame(404, $this->statusCode(), $method.' '.$path);
        }
        self::assertSame('<h1>neu</h1>', $this->api('GET', $env.'/files/content?path=/index.html', $this->owner)['content'], 'the file is intact');
    }

    public function testTerminalSessions(): void
    {
        $env = '/environments/'.$this->environment->getId();
        $session = $this->api('POST', $env.'/terminal-sessions', $this->owner, ['cols' => 100, 'rows' => 30]);
        self::assertContains($this->statusCode(), [200, 201], json_encode($session));
        foreach ([['POST', '/terminal-sessions'], ['DELETE', '/terminal-sessions/'.$session['id']]] as [$method, $path]) {
            $this->api($method, $env.$path, $this->editor);
            self::assertSame(403, $this->statusCode(), 'editor '.$method);
            $this->api($method, $env.$path, $this->other);
            self::assertSame(404, $this->statusCode(), 'other '.$method);
        }
        $this->api('DELETE', $env.'/terminal-sessions/'.$session['id'], $this->owner);
        self::assertSame(204, $this->statusCode());
    }
}
