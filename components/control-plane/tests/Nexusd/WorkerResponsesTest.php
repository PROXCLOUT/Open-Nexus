<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use App\Nexusd\Actor;
use App\Nexusd\NexusdClient;
use App\Nexusd\NexusdException;
use App\Nexusd\Signer;
use App\Nexusd\WorkerResponses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/** T-MN-6 (ADR-0029, T6): a hostile worker answers with oversized, malformed or foreign-addressed data; the control plane discards it. */
final class WorkerResponsesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/nexus-worker-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]), $pem);
        file_put_contents($this->dir.'/key.pem', $pem);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/key.pem');
        @rmdir($this->dir);
    }

    /** @return iterable<string, array{string}> */
    public static function hostile(): iterable
    {
        yield 'empty' => [''];
        yield 'not json' => ['<html>'];
        yield 'list' => ['[1,2]'];
        yield 'ok is a string' => ['{"ok":"true","result":{}}'];
        yield 'ok without type' => ['{"result":{}}'];
        yield 'result is a string' => ['{"ok":true,"result":"x"}'];
        yield 'ok and error' => ['{"ok":true,"result":{},"error":{"code":"a.b"}}'];
        yield 'error without code' => ['{"ok":false,"error":{}}'];
        yield 'error code with markup' => ['{"ok":false,"error":{"code":"<script>alert(1)</script>"}}'];
        yield 'error code too long' => ['{"ok":false,"error":{"code":"a.'.str_repeat('b', 200).'"}}'];
        yield 'too deep' => [str_repeat('[', 100).str_repeat(']', 100)];
        yield 'too big' => ['{"ok":true,"result":{"x":"'.str_repeat('a', WorkerResponses::MAX_BYTES).'"}}'];
        yield 'invalid utf-8' => ["{\"ok\":true,\"result\":{\"x\":\"\xff\"}}"];
    }

    #[DataProvider('hostile')]
    public function testHostileAnswersAreDiscarded(string $content): void
    {
        $this->expectException(NexusdException::class);
        WorkerResponses::decode($content);
    }

    public function testAGoodAnswerPassesAndAnErrorKeepsOnlyItsCodeAndAShortMessage(): void
    {
        self::assertSame(['a' => 1], WorkerResponses::decode('{"ok":true,"result":{"a":1}}')['result']);
        $error = WorkerResponses::decode(json_encode(['ok' => false, 'error' => ['code' => 'node.not_admitted', 'message' => str_repeat("x\n", 400)]]))['error'];
        self::assertSame('node.not_admitted', $error['code']);
        self::assertLessThanOrEqual(300, mb_strlen($error['message']));
        self::assertStringNotContainsString("\n", $error['message']);
    }

    /** The batch of events must fit the request: count, shape, hash form; the node of an event is never read from the body */
    public function testEventBatchesAreChecked(): void
    {
        $ok = ['seq' => 1, 'hash' => str_repeat('a', 64), 'node_id' => 'node_OTHER'];
        $batch = WorkerResponses::events(['events' => [$ok], 'lastSeq' => 1, 'headHash' => str_repeat('a', 64)], 10);
        self::assertSame(1, $batch['lastSeq']);
        foreach ([
            ['events' => [$ok, $ok, $ok], 'lastSeq' => 3], // more than asked for
            ['events' => [['seq' => '1', 'hash' => str_repeat('a', 64)]], 'lastSeq' => 1], // seq not an int
            ['events' => [['seq' => 1, 'hash' => 'nothex']], 'lastSeq' => 1],
            ['events' => 'x', 'lastSeq' => 1],
            ['events' => [$ok], 'lastSeq' => -5],
            ['events' => [$ok], 'lastSeq' => 1, 'headHash' => str_repeat('a', 500)],
        ] as $bad) {
            try {
                WorkerResponses::events($bad, 2);
                self::fail('accepted: '.json_encode($bad));
            } catch (NexusdException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function relayClient(string $answer, array &$seen): NexusdClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer, &$seen) {
            $seen[] = [$method, $url, $options['headers'] ?? []];

            return new MockResponse($answer, ['http_code' => 200]);
        }, 'http://127.0.0.1:7720');

        return new NexusdClient($http, new Signer($this->dir.'/key.pem', $this->dir), new Actor($this->createStub(Security::class), new RequestStack()), boundNodeId: 'node_W1');
    }

    public function testAWorkerClientGoesThroughTheRelayBoundToTheNodeAndValidatesAnswers(): void
    {
        $seen = [];
        $client = $this->relayClient('{"ok":true,"result":{"nodeId":"node_EVIL","x":1}}', $seen);
        // the answer's own `nodeId` is only data: the client talks to the node it was built for, with that node in every signature
        self::assertSame(['nodeId' => 'node_EVIL', 'x' => 1], $client->call('node.info'));
        self::assertSame(['POST', 'http://127.0.0.1:7720/v1/nodes/node_W1/ops'], [$seen[0][0], $seen[0][1]]);
        self::assertContains('X-Nexus-Node: node_W1', $seen[0][2]);
        self::assertCount(1, $seen, 'no node.info round to learn an id: the node is bound from the start');

        foreach (['<html>', '{"ok":"yes"}', '{"ok":true,"result":[1]}x'] as $hostile) {
            $seen = [];
            try {
                $this->relayClient($hostile, $seen)->call('host.health');
                self::fail('accepted');
            } catch (NexusdException $e) {
                self::assertSame('nexusd.unavailable', $e->errorCode);
            }
        }
        $seen = [];
        $this->expectException(NexusdException::class);
        $this->relayClient('{"events":[{"seq":1}],"ok":true,"lastSeq":1}', $seen)->events(0, 10); // an event without a hash
    }

    public function testRelayErrorsKeepTheirCode(): void
    {
        $seen = [];
        try {
            $this->relayClient('{"ok":false,"error":{"code":"node.not_admitted"}}', $seen)->call('cell.list');
            self::fail('no error');
        } catch (NexusdException $e) {
            self::assertSame('node.not_admitted', $e->errorCode);
        }
    }
}
