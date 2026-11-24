<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Node;
use App\Hosting\Stream\HttpStreamRelay;
use App\Hosting\Stream\StreamRelay;
use App\Nexusd\Actor;
use App\Nexusd\Signer;
use App\Tests\Support\FakeStreamRelay;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Terminal and file streams through the stream relay: tokens instead of signed links, binary upload addresses, the request to the relay itself. */
final class StreamRelayTest extends HostingTestCase
{
    private function base(): string
    {
        return '/environments/'.$this->environment->getId();
    }

    private function relay(): FakeStreamRelay
    {
        $relay = static::getContainer()->get(FakeStreamRelay::class);
        $relay->enabled = true;

        return $relay;
    }

    public function testTerminalSessionGetsARelayTokenInsteadOfASignedLink(): void
    {
        $relay = $this->relay();
        $session = $this->api('POST', $this->base().'/terminal-sessions', $this->owner, ['cols' => 100, 'rows' => 30]);
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertCount(1, $relay->registered);
        $registered = $relay->registered[0];
        self::assertSame(StreamRelay::TERMINAL, $registered['kind']);
        self::assertStringStartsWith('term-', $registered['ticket']);
        self::assertStringNotContainsString($registered['ticket'], $session['wsUrl'], 'the nexusd ticket never reaches the browser');
        self::assertStringEndsWith('/ws/terminal/'.$registered['token'], $session['wsUrl']);
        self::assertNull(static::getContainer()->get(\App\Hosting\Files\SignedLinks::class)->verify($registered['token'], 'terminal'), 'a relay token is not a signed link');
    }

    public function testRelayOutageIsABadGatewayNotASession(): void
    {
        $relay = $this->relay();
        $relay->down = true;
        $this->api('POST', $this->base().'/terminal-sessions', $this->owner, ['cols' => 100, 'rows' => 30]);
        $this->assertProblem(502, 'relay.unavailable');
    }

    public function testDownloadLinkPointsAtTheRelay(): void
    {
        $relay = $this->relay();
        $this->nexusd->hosting->put($this->environment->cellId(), null, '/dir/Mein Bild.png', 'abc');
        $link = $this->api('POST', $this->base().'/files/download', $this->owner, ['path' => '/dir/Mein Bild.png']);
        self::assertSame(200, $this->statusCode(), json_encode($link));
        self::assertSame(3, $link['sizeBytes']);
        $r = $relay->registered[0];
        self::assertSame([StreamRelay::DOWNLOAD, 3, 'Mein Bild.png'], [$r['kind'], $r['maxBytes'], $r['fileName']]);
        self::assertStringEndsWith('/stream/download/'.$r['token'], $link['url']);
        self::assertStringStartsWith('tk-', $r['ticket']);
        self::assertStringNotContainsString($r['ticket'], $link['url'], 'the nexusd ticket never reaches the browser');
    }

    public function testUploadLinkAnnouncesOneFileAndRespectsTheRules(): void
    {
        // without a relay the client falls back to the multipart upload
        $this->api('POST', $this->base().'/files/upload-link', $this->owner, ['path' => '/', 'name' => 'a.bin']);
        $this->assertProblem(409, 'files.stream_unavailable');

        $relay = $this->relay();
        $link = $this->api('POST', $this->base().'/files/upload-link', $this->owner, ['path' => '/up/', 'name' => 'logo.png', 'sizeBytes' => 1000]);
        self::assertSame(200, $this->statusCode(), json_encode($link));
        self::assertSame('POST', $link['method']);
        self::assertSame(100 * 1048576, $link['maxBytes']);
        $r = $relay->registered[0];
        self::assertSame([StreamRelay::UPLOAD, 100 * 1048576], [$r['kind'], $r['maxBytes']]);
        self::assertStringEndsWith('/stream/upload/'.$r['token'], $link['url']);
        $prepare = $this->nexusd->callsOf('files.upload.prepare')[0];
        self::assertSame(['/up', 'logo.png', false], [$prepare['dir'], $prepare['name'], $prepare['overwrite']]);

        // over the limit, names with a path, existing files
        $this->api('POST', $this->base().'/files/upload-link', $this->owner, ['path' => '/', 'name' => 'x.bin', 'sizeBytes' => 101 * 1048576]);
        $this->assertProblem(413, 'files.too_large');
        $this->api('POST', $this->base().'/files/upload-link', $this->owner, ['path' => '/', 'name' => '..']);
        $this->assertProblem(422, 'files.path_invalid');
        $this->nexusd->hosting->put($this->environment->cellId(), null, '/exists.txt', 'old');
        $this->api('POST', $this->base().'/files/upload-link', $this->owner, ['path' => '/', 'name' => 'exists.txt']);
        $this->assertProblem(409, 'files.exists');
        $snapshots = count($this->nexusd->callsOf('snapshot.create'));
        $this->api('POST', $this->base().'/files/upload-link', $this->owner, ['path' => '/', 'name' => 'exists.txt', 'overwrite' => true]);
        self::assertSame(200, $this->statusCode());
        self::assertCount($snapshots + 1, $this->nexusd->callsOf('snapshot.create'), 'a snapshot before an existing file is replaced');
    }

    public function testTheRegistrationRequestIsSignedAndCarriesOnlyTheTokenHash(): void
    {
        $dir = sys_get_temp_dir().'/nxrelay'.bin2hex(random_bytes(4));
        mkdir($dir);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
        openssl_pkey_export($key, $pem);
        file_put_contents($dir.'/k.pem', $pem);
        $captured = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'body' => $options['body'], 'headers' => $options['normalized_headers']];

            return new MockResponse('{"ok":true}', ['http_code' => 200]);
        });
        $actor = static::getContainer()->get(Actor::class);
        $relay = new HttpStreamRelay('http://127.0.0.1:7710/', new Signer($dir.'/k.pem', $dir), $actor, $http);
        self::assertTrue($relay->enabled());

        $node = $this->environment->getProject()->getNode();
        $token = $relay->register($node, StreamRelay::DOWNLOAD, 'ticket-abcdefghijklmnop', 42, 'a.zip');
        self::assertSame(['POST', 'http://127.0.0.1:7710/v1/streams'], [$captured['method'], $captured['url']]);
        $body = json_decode($captured['body'], true);
        self::assertSame(hash('sha256', $token), $body['tokenHash']);
        self::assertStringNotContainsString($token, $captured['body'], 'the relay never sees the token itself');
        self::assertSame(['download', 'ticket-abcdefghijklmnop', 42, 'a.zip'], [$body['kind'], $body['ticket'], $body['maxBytes'], $body['fileName']]);
        $timestamp = substr($captured['headers']['x-nexus-timestamp'][0], strlen('X-Nexus-Timestamp: '));
        $actorHeader = substr($captured['headers']['x-nexus-actor'][0], strlen('X-Nexus-Actor: '));
        $signature = base64_decode(substr($captured['headers']['x-nexus-signature'][0], strlen('X-Nexus-Signature: ')));
        $public = openssl_pkey_get_details($key)['key'];
        self::assertSame(1, openssl_verify($timestamp."\n".$actorHeader."\n".$captured['body'], $signature, $public, 0));

        self::assertSame('unix:/run/nexusd/nexusd.sock', HttpStreamRelay::nodeAddress('unix:///run/nexusd/nexusd.sock'));
        self::assertSame('http://10.77.0.2:7701', HttpStreamRelay::nodeAddress('http://10.77.0.2:7701/'));

        // a relay that does not answer 200 is "unavailable", and a disabled one says so
        $down = new HttpStreamRelay('http://127.0.0.1:7710', new Signer($dir.'/k.pem', $dir), $actor, new MockHttpClient(new MockResponse('', ['http_code' => 401])));
        try {
            $down->register($node, StreamRelay::TERMINAL, 'ticket-abcdefghijklmnop');
            self::fail('expected relay.unavailable');
        } catch (\App\Api\ProblemException $e) {
            self::assertSame('relay.unavailable', $e->errorCode);
        }
        self::assertFalse((new HttpStreamRelay('', new Signer($dir.'/k.pem', $dir), $actor, $http))->enabled());
        unlink($dir.'/k.pem');
        rmdir($dir);
        self::assertInstanceOf(Node::class, $node);
    }
}
