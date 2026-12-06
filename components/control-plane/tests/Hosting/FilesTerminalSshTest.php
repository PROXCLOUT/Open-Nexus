<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Backup;
use App\Hosting\Files\SignedLinks;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FilesTerminalSshTest extends HostingTestCase
{
    private function base(?\App\Entity\Environment $environment = null): string
    {
        return '/environments/'.($environment ?? $this->environment)->getId();
    }

    private function cell(): string
    {
        return $this->environment->cellId();
    }

    private function ed25519(): string
    {
        $blob = pack('N', 11).'ssh-ed25519'.pack('N', 32).random_bytes(32);

        return 'ssh-ed25519 '.base64_encode($blob).' laptop';
    }

    public function testListAndReadAndSaveWithSnapshotAndConflict(): void
    {
        $this->nexusd->hosting->put($this->cell(), null, '/index.html', '<h1>hi</h1>');
        $list = $this->api('GET', $this->base().'/files?path=/', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($list));
        self::assertSame(['index.html'], array_column($list['entries'], 'name'));
        self::assertFalse($list['ephemeral']);

        $file = $this->api('GET', $this->base().'/files/content?path=/index.html', $this->owner);
        self::assertSame('<h1>hi</h1>', $file['content']);

        $saved = $this->api('PUT', $this->base().'/files/content', $this->owner, ['path' => '/index.html', 'content' => '<h1>new</h1>', 'expectedMtime' => $file['mtime']]);
        self::assertSame(200, $this->statusCode(), json_encode($saved));
        self::assertNotNull($saved['snapshotId']);
        self::assertNotNull($saved['backupId']);
        self::assertNotNull($this->em->find(Backup::class, $saved['backupId']));
        self::assertSame(['snapshot.create', 'files.write'], array_slice(array_values(array_intersect($this->nexusd->log, ['snapshot.create', 'files.write'])), -2), 'the snapshot comes first');

        $this->api('PUT', $this->base().'/files/content', $this->owner, ['path' => '/index.html', 'content' => 'x', 'expectedMtime' => $file['mtime']]);
        $this->assertProblem(409, 'files.conflict');
        self::assertSame($saved['mtime'], json_decode($this->client->getResponse()->getContent(), true)['params']['mtime']);
        self::assertSame($saved['mtime'], json_decode($this->client->getResponse()->getContent(), true)['params']['currentMtime']);

        $this->api('PUT', $this->base().'/files/content', $this->owner, ['path' => '/index.html', 'content' => 'x', 'expectedMtime' => null]);
        $this->assertProblem(409, 'files.exists');
        $new = $this->api('PUT', $this->base().'/files/content', $this->owner, ['path' => '/new.txt', 'content' => 'a', 'expectedMtime' => null]);
        self::assertNull($new['snapshotId'], 'a new file has nothing to protect');
    }

    public function testPathRulesAndTextRules(): void
    {
        foreach (['/../etc/passwd', "/a\0b"] as $path) {
            $this->api('GET', $this->base().'/files?path='.rawurlencode($path), $this->owner);
            $this->assertProblem(422, 'files.path_invalid');
        }
        $this->nexusd->hosting->put($this->cell(), null, '/bin.dat', "a\0b");
        $bin = $this->api('GET', $this->base().'/files/content?path=/bin.dat', $this->owner);
        self::assertTrue($bin['binary']);
        self::assertStringContainsString('/downloads/files/', $bin['downloadUrl']);
        $this->api('GET', $this->base().'/files/content?path=/missing', $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testDownloadLinkIsSignedShortLivedAndBoundToTheUser(): void
    {
        $this->nexusd->hosting->put($this->cell(), null, '/a.txt', 'abc');
        $link = $this->api('POST', $this->base().'/files/download', $this->owner, ['path' => '/a.txt']);
        self::assertSame(200, $this->statusCode(), json_encode($link));
        self::assertSame(3, $link['sizeBytes']);
        $token = basename($link['url']);
        $links = static::getContainer()->get(SignedLinks::class);
        $claims = $links->verify($token, 'files');
        self::assertSame('/a.txt', $claims['path']);
        self::assertStringStartsWith('tk-', $claims['ticket']);
        self::assertNull($links->verify($token.'x', 'files'));
        self::assertNull($links->verify($token, 'terminal'));
        self::assertNull($links->verify($token, 'files', new \DateTimeImmutable('+2 minutes')), 'expired');
        self::assertStringNotContainsString($claims['ticket'], $token, 'the nexusd ticket is encrypted inside');
    }

    public function testUploadAndOps(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, 'hello');
        $send = fn (array $params, string $name = 'a.txt') => $this->client->request('POST', '/api/v1'.$this->base().'/files/upload', $params, ['file' => new UploadedFile($tmp, $name, null, null, true)], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        $send(['path' => '/up']);
        self::assertSame(200, $this->statusCode(), $this->client->getResponse()->getContent());
        self::assertSame('/up/a.txt', json_decode($this->client->getResponse()->getContent(), true)['path']);
        $send(['path' => '/up']);
        $this->assertProblem(409, 'files.exists');
        $send(['path' => '/up', 'overwrite' => '1']);
        self::assertSame(200, $this->statusCode());
        self::assertSame(1, $this->nexusd->count('snapshot.create'), 'overwrite takes a snapshot first');
        $send(['path' => '/up'], '../evil.txt');
        self::assertSame('/up/evil.txt', json_decode($this->client->getResponse()->getContent(), true)['path'], 'names are cleaned');

        $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'mkdir', 'paths' => ['/dir']]);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'chmod', 'paths' => ['/up/a.txt'], 'mode' => '4755']);
        $this->assertProblem(422, 'files.mode_invalid');
        $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'chmod', 'paths' => ['/up/a.txt'], 'mode' => '600']);
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['affected']);
        $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'move', 'paths' => ['/up/a.txt'], 'target' => '/dir']);
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['affected']);

        $this->nexusd->hosting->put($this->cell(), null, '/up', '', 'dir');
        $plan = $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'delete', 'paths' => ['/up', '/dir']]);
        self::assertSame(200, $this->statusCode());
        self::assertTrue($plan['destructive']);
        self::assertSame('plan.files_delete', $plan['steps'][0]['key']);
        $done = $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'delete', 'paths' => ['/up', '/dir'], 'confirm' => true]);
        self::assertSame('delete', $done['op']);
        self::assertNotNull($done['snapshotId']);

        $this->nexusd->hosting->put($this->cell(), null, '/evil.zip', 'x ../ y');
        $this->api('POST', $this->base().'/files/ops', $this->owner, ['op' => 'extract', 'paths' => ['/evil.zip'], 'target' => '/out']);
        $this->assertProblem(422, 'files.archive_unsafe');
    }

    public function testEphemeralServiceFilesAreMarked(): void
    {
        $service = new \App\Entity\Service($this->managed($this->environment), 'api', 'app', ['runtime' => 'container', 'source' => ['type' => 'image', 'image' => 'x', 'tag' => 'y'], 'build' => 'auto', 'port' => 80]);
        $this->em->persist($service);
        $this->em->flush();
        $list = $this->api('GET', $this->base().'/files?serviceId='.$service->getId(), $this->owner);
        self::assertSame([true, 'files.ephemeral_warning'], [$list['ephemeral'], $list['warningKey']]);
        $this->api('GET', $this->base().'/files?serviceId=nope', $this->owner);
        self::assertSame(404, $this->statusCode());
    }

    public function testTerminalSessionsAreLimitedAndSignedAndClosable(): void
    {
        $session = $this->api('POST', $this->base().'/terminal-sessions', $this->owner, ['cols' => 100, 'rows' => 30]);
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertStringStartsWith('ws://', $session['wsUrl']);
        $token = basename($session['wsUrl']);
        $claims = static::getContainer()->get(SignedLinks::class)->verify($token, 'terminal');
        self::assertSame($session['id'], $claims['sid']);
        self::assertStringStartsWith('term-', $claims['ticket']);
        $open = $this->nexusd->callsOf('terminal.open')[0];
        self::assertSame([100, 30, false, null], [$open['cols'], $open['rows'], $open['record'], $open['service']]);

        $this->api('POST', $this->base().'/terminal-sessions', $this->owner);
        $this->api('POST', $this->base().'/terminal-sessions', $this->owner);
        $this->api('POST', $this->base().'/terminal-sessions', $this->owner);
        $this->assertProblem(409, 'terminal.limit');
        $this->client->request('DELETE', '/api/v1'.$this->base().'/terminal-sessions/'.$session['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->login($this->owner)]);
        self::assertSame(204, $this->statusCode());
        $this->api('POST', $this->base().'/terminal-sessions', $this->owner);
        self::assertSame(201, $this->statusCode());
    }

    /** Host E2E 2026-11-25: when the port forward fails, the gateway must not stay marked as applied (it was never published afterwards) */
    public function testFailedPortForwardLeavesTheGatewayUnapplied(): void
    {
        $this->nexusd->failures['node.ports.set'] = new \App\Nexusd\NexusdException('backend.error', 500);
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$this->ed25519()]]);
        self::assertSame(502, $this->statusCode());
        unset($this->nexusd->failures['node.ports.set']);
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$this->ed25519()]]);
        self::assertSame(201, $this->statusCode());
        self::assertSame(2, $this->nexusd->count('ssh.gateway.set'), 'the second call applied the gateway again');
    }

    public function testSshUsersAreValidatedAndShellNeedsReauth(): void
    {
        $key = $this->ed25519();
        $user = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$key]]);
        self::assertSame(201, $this->statusCode(), json_encode($user));
        self::assertFalse($user['shell']);
        self::assertSame('active', $user['status']);
        self::assertStringStartsWith('SHA256:', $user['publicKeys'][0]['fingerprint']);
        $set = $this->nexusd->callsOf('ssh.user.set')[0];
        self::assertSame('deploy@alpha', $set['login']);
        self::assertSame([trim(explode(' laptop', $key)[0])], $set['publicKeys']);
        self::assertSame(1, $this->nexusd->count('ssh.gateway.set'));
        $conn = $this->api('GET', $this->base().'/ssh', $this->owner);
        self::assertSame(['<user>@alpha', 2222], [$conn['usernamePattern'], $conn['port']]);
        self::assertSame(['alpha', false, 16], [$conn['loginSuffix'], $conn['allowPasswordAuth'], $conn['passwordMinLength']]); // keys only since 2026-12-06 (HP-06)

        foreach ([['command="rm -rf /" '.$key, 'options'], ['ssh-dss AAAA', 'type'], ['ssh-ed25519 notbase64!!', 'format']] as [$line, $reason]) {
            $r = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'x'.substr(md5($line), 0, 4), 'publicKeys' => [$line]]);
            self::assertSame([422, 'ssh.key_invalid', $reason], [$this->statusCode(), $r['code'], $r['params']['reason']]);
        }
        $short = 'ssh-rsa '.base64_encode(pack('N', 7).'ssh-rsa'.pack('N', 1).chr(3).pack('N', 128).random_bytes(128));
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'rsa1', 'publicKeys' => [$short]]);
        $this->assertProblem(422, 'ssh.key_invalid');
        $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$key]]);
        $this->assertProblem(409, 'ssh.user_exists');

        $this->autoReauth = false;
        $this->api('PATCH', $this->base().'/ssh-users/'.$user['id'], $this->owner, ['shell' => true]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
        $updated = $this->api('PATCH', $this->base().'/ssh-users/'.$user['id'], $this->owner, ['shell' => true, 'publicKeys' => [$this->ed25519()]]);
        self::assertSame([200, true], [$this->statusCode(), $updated['shell']]);

        $plan = $this->api('DELETE', $this->base().'/ssh-users/'.$user['id'], $this->owner);
        self::assertTrue($plan['destructive']);
        $this->api('DELETE', $this->base().'/ssh-users/'.$user['id'], $this->owner, ['confirm' => true]);
        self::assertSame([], $this->nexusd->hosting->sshUsers);
    }

    public function testCustomersNeverTouchForeignEnvironments(): void
    {
        $this->nexusd->hosting->put($this->cell(), null, '/index.html', 'secret');
        $user = $this->api('POST', $this->base().'/ssh-users', $this->owner, ['username' => 'deploy', 'publicKeys' => [$this->ed25519()]]);
        $session = $this->api('POST', $this->base().'/terminal-sessions', $this->owner);
        foreach ([
            ['GET', '/files'], ['GET', '/files/content?path=/index.html'], ['PUT', '/files/content'], ['POST', '/files/download'], ['POST', '/files/ops'],
            ['GET', '/ssh'], ['GET', '/ssh-users'], ['POST', '/ssh-users'], ['GET', '/ssh-users/'.$user['id']], ['DELETE', '/ssh-users/'.$user['id']],
            ['POST', '/terminal-sessions'], ['DELETE', '/terminal-sessions/'.$session['id']],
        ] as [$method, $path]) {
            $this->api($method, $this->base().$path, $this->other, ['path' => '/index.html', 'content' => 'x', 'op' => 'delete', 'paths' => ['/x'], 'username' => 'zz', 'publicKeys' => [$this->ed25519()]]);
            self::assertSame(404, $this->statusCode(), "$method $path");
        }
        // an own environment does not know the foreign ssh user either
        $this->api('GET', $this->base($this->foreign).'/ssh-users/'.$user['id'], $this->other);
        self::assertSame(404, $this->statusCode());
    }
}
