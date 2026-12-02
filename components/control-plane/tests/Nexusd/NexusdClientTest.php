<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use App\Nexusd\Actor;
use App\Nexusd\NexusdClient;
use App\Nexusd\NexusdException;
use App\Nexusd\Signer;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/** B-05/B-16: a request is signed for ONE node; the node tells the client its id (node.info is the only unbound call). */
final class NexusdClientTest extends TestCase
{
    private string $dir;
    private \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/nexus-client-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
        openssl_pkey_export($this->key, $pem);
        file_put_contents($this->dir.'/key.pem', $pem);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/key.pem');
        @rmdir($this->dir);
    }

    /** @param list<array<string, mixed>> $answers @param list<array{method: string, headers: array<string, string>, body: string, url: string}> $seen */
    private function client(array $answers, array &$seen): NexusdClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers, &$seen) {
            $headers = [];
            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }
            $seen[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => (string) ($options['body'] ?? '')];

            return new MockResponse(json_encode(array_shift($answers)), ['http_code' => 200]);
        }, 'http://localhost');
        $security = $this->createStub(Security::class);

        return new NexusdClient($http, new Signer($this->dir.'/key.pem', $this->dir), new Actor($security, new RequestStack()));
    }

    /** The signed material of a request as nexusd rebuilds it, and whether the signature verifies */
    private function verifies(array $request, string $payload, ?string $node): bool
    {
        $h = $request['headers'];
        $material = $h['x-nexus-timestamp']."\n".$h['x-nexus-actor']."\n".($node === null ? '' : "node:{$node}\n").$payload;

        return openssl_verify($material, base64_decode($h['x-nexus-signature']), openssl_pkey_get_details($this->key)['key'], 0) === 1;
    }

    public function testNodeInfoIsUnboundAndEveryOtherCallIsBound(): void
    {
        $seen = [];
        $client = $this->client([
            ['ok' => true, 'result' => ['nodeId' => 'node_abc123']],
            ['ok' => true, 'result' => ['cells' => []]],
            ['ok' => true, 'result' => ['cells' => []]],
        ], $seen);

        $client->call('cell.list');
        $client->call('cell.list');

        self::assertCount(3, $seen, 'node.info once, then the two calls (the id is remembered)');
        self::assertStringContainsString('"op":"node.info"', $seen[0]['body']);
        self::assertArrayNotHasKey('x-nexus-node', $seen[0]['headers']);
        self::assertTrue($this->verifies($seen[0], $seen[0]['body'], null));
        foreach ([1, 2] as $i) {
            self::assertSame('node_abc123', $seen[$i]['headers']['x-nexus-node']);
            self::assertTrue($this->verifies($seen[$i], $seen[$i]['body'], 'node_abc123'), 'the node is part of the signature');
            self::assertFalse($this->verifies($seen[$i], $seen[$i]['body'], null), 'and not the old form');
        }
    }

    public function testEventsAreBoundToo(): void
    {
        $seen = [];
        $client = $this->client([
            ['ok' => true, 'result' => ['nodeId' => 'node_abc123']],
            ['ok' => true, 'events' => [], 'lastSeq' => 0, 'headHash' => ''],
        ], $seen);

        $client->events(0, 10);

        self::assertSame('node_abc123', $seen[1]['headers']['x-nexus-node']);
        self::assertTrue($this->verifies($seen[1], '/v1/events?after=0&limit=10', 'node_abc123'));
    }

    public function testANodeWithANewIdentityIsLearnedAgainOnce(): void
    {
        $seen = [];
        $client = $this->client([
            ['ok' => true, 'result' => ['nodeId' => 'node_old']],
            ['ok' => false, 'error' => ['code' => 'auth.node_mismatch', 'message' => 'x']],
            ['ok' => true, 'result' => ['nodeId' => 'node_new']],
            ['ok' => true, 'result' => ['cells' => []]],
        ], $seen);

        self::assertSame(['cells' => []], $client->call('cell.list'));
        self::assertSame('node_new', $seen[3]['headers']['x-nexus-node']);
    }

    public function testAPersistentMismatchIsAnError(): void
    {
        $seen = [];
        $mismatch = ['ok' => false, 'error' => ['code' => 'auth.node_mismatch', 'message' => 'x']];
        $client = $this->client([['ok' => true, 'result' => ['nodeId' => 'node_a']], $mismatch, ['ok' => true, 'result' => ['nodeId' => 'node_b']], $mismatch], $seen);

        try {
            $client->call('cell.list');
            self::fail('a second mismatch is an error');
        } catch (NexusdException $e) {
            self::assertSame('auth.node_mismatch', $e->errorCode);
        }
    }

    public function testAnOlderNexusdWithoutAnIdIsCalledWithoutBinding(): void
    {
        $seen = [];
        $client = $this->client([['ok' => true, 'result' => []], ['ok' => true, 'result' => ['cells' => []]]], $seen);

        $client->call('cell.list');

        self::assertArrayNotHasKey('x-nexus-node', $seen[1]['headers']);
        self::assertTrue($this->verifies($seen[1], $seen[1]['body'], null));
    }

    /** Real host 2026-11-28: workload.deploy (php + node install) died at the 120 s default with nexusd.unavailable */
    public function testProvisioningOpsWaitLongerThanTheDefault(): void
    {
        $timeouts = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$timeouts) {
            $body = json_decode((string) $options['body'], true);
            $timeouts[$body['op']] = $options['timeout'];

            return new MockResponse(json_encode(['ok' => true, 'result' => ['nodeId' => 'n1']]), ['http_code' => 200]);
        }, 'http://localhost');
        $client = new NexusdClient($http, new Signer($this->dir.'/key.pem', $this->dir), new Actor($this->createStub(Security::class), new RequestStack()));
        foreach (['workload.deploy', 'database.create', 'cell.list'] as $op) {
            $client->call($op, []);
        }
        self::assertGreaterThanOrEqual(600, $timeouts['workload.deploy']);
        self::assertGreaterThanOrEqual(600, $timeouts['database.create']);
        self::assertSame(120, (int) $timeouts['cell.list']);
    }

    /** Real host 2026-11-29 (KIWI): a store script longer than nexusd's 140 s ended as a generic `backend.error` (HTTP 500 after 140 s) */
    public function testAnOperationThatRanIntoNexusdsTimeLimitIsToldApart(): void
    {
        $now = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$now) {
            if (json_decode((string) $options['body'], true)['op'] === 'node.info') {
                return new MockResponse(json_encode(['ok' => true, 'result' => ['nodeId' => 'n1']]), ['http_code' => 200]);
            }
            $now += 140_000_000_000; // the operation ran for 140 s

            return new MockResponse(json_encode(['ok' => false, 'error' => ['code' => 'backend.error', 'message' => 'backend failure']]), ['http_code' => 500]);
        }, 'http://localhost');
        $client = new NexusdClient($http, new Signer($this->dir.'/key.pem', $this->dir), new Actor($this->createStub(Security::class), new RequestStack()), static function () use (&$now): int {
            return $now;
        });
        try {
            $client->call('store.script.run', []);
            self::fail('must throw');
        } catch (NexusdException $e) {
            self::assertSame('nexusd.op_timeout', $e->errorCode, 'after 140 s: a clear error');
            self::assertSame(500, $e->httpStatus);
        }
    }

    public function testAQuickBackendErrorStaysABackendError(): void
    {
        $answers = [['ok' => true, 'result' => ['nodeId' => 'n1']], ['ok' => false, 'error' => ['code' => 'backend.error', 'message' => 'backend failure']]];
        $http = new MockHttpClient(function () use (&$answers) {
            return new MockResponse(json_encode(array_shift($answers)), ['http_code' => 500]);
        }, 'http://localhost');
        $client = new NexusdClient($http, new Signer($this->dir.'/key.pem', $this->dir), new Actor($this->createStub(Security::class), new RequestStack()));
        try {
            $client->call('cell.list', []);
            self::fail('must throw');
        } catch (NexusdException $e) {
            self::assertSame('backend.error', $e->errorCode);
        }
    }
}
