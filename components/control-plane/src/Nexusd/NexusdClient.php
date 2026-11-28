<?php

declare(strict_types=1);

namespace App\Nexusd;

use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Signed (Ed25519) typed operations against ONE nexusd instance, see contracts/nexusd-ops.md.
 *
 * Every request after the first is bound to the node (`X-Nexus-Node`, part of the signed material): a signed request captured on one node is worthless on
 * another (B-05, B-16). The id comes from the node itself (`node.info`, the one call that needs no binding) and is learned again if the node answers `auth.node_mismatch`.
 */
final class NexusdClient implements NexusdClientInterface
{
    private ?string $nodeId = null;

    public function __construct(private readonly HttpClientInterface $http, private readonly Signer $signer, private readonly Actor $actor)
    {
    }

    public function call(string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        $requestId ??= (string) new Ulid();
        if ($op === 'node.info') {
            return $this->send($op, $args, $requestId, $approval, null);
        }
        try {
            return $this->send($op, $args, $requestId, $approval, $this->nodeId());
        } catch (NexusdException $e) {
            if ($e->errorCode !== 'auth.node_mismatch') {
                throw $e;
            }
            $this->nodeId = null; // the node has a new identity (re-installed): learn it again, once
        }

        return $this->send($op, $args, $requestId, $approval, $this->nodeId());
    }

    public function events(int $after, int $limit = 500): array
    {
        $uri = '/v1/events?after='.max(0, $after).'&limit='.max(1, min(1000, $limit));
        $nodeId = $this->nodeId();
        $timestamp = (string) time();
        $actor = 'system:ingest';
        $headers = ['X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor, 'X-Nexus-Signature' => $this->signer->sign(self::material($timestamp, $actor, $nodeId).$uri)];
        $nodeId === null || $headers['X-Nexus-Node'] = $nodeId;
        try {
            $response = $this->http->request('GET', $uri, ['headers' => $headers]);
            $status = $response->getStatusCode(false);
            $data = json_decode($response->getContent(false), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new NexusdException('nexusd.unavailable');
        }
        if (($data['ok'] ?? false) !== true) {
            throw new NexusdException($data['error']['code'] ?? 'nexusd.unavailable', $status, $data['error']['message'] ?? '');
        }

        return ['events' => $data['events'] ?? [], 'lastSeq' => (int) ($data['lastSeq'] ?? 0), 'headHash' => (string) ($data['headHash'] ?? '')];
    }

    /** The id the node reports for itself; null if it reports none (an older nexusd: no binding) */
    private function nodeId(): ?string
    {
        if ($this->nodeId === null) {
            $id = $this->send('node.info', [], (string) new Ulid(), null, null)['nodeId'] ?? null;
            $this->nodeId = is_string($id) && preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $id) === 1 ? $id : null;
        }

        return $this->nodeId;
    }

    /** What is signed: timestamp, actor and, for a bound request, the node, then the payload (contracts/nexusd-ops.md) */
    private static function material(string $timestamp, string $actor, ?string $nodeId): string
    {
        return $timestamp."\n".$actor."\n".($nodeId === null ? '' : 'node:'.$nodeId."\n");
    }

    /** Provisioning ops that install packages (apt, Node tarball) and answer when done: real host 2026-11-28, workload.deploy with php + node died at exactly 120 s (nexusd.unavailable) */
    private const LONG_OPS = ['workload.deploy' => 900, 'runtime.install' => 900, 'database.create' => 600, 'cell.clone' => 600];

    private function send(string $op, array $args, string $requestId, ?array $approval, ?string $nodeId): array
    {
        $body = json_encode(
            ['requestId' => $requestId, 'op' => $op, 'args' => $args === [] ? new \stdClass() : $args, 'approval' => $approval],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        $timestamp = (string) time();
        $actor = $this->actor->current();
        $signature = $this->signer->sign(self::material($timestamp, $actor, $nodeId).$body);
        $headers = ['Content-Type' => 'application/json', 'X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor, 'X-Nexus-Signature' => $signature];
        $nodeId === null || $headers['X-Nexus-Node'] = $nodeId;

        try {
            // nexusd answers when the work is done: ops with a run time of their own (store scripts) wait that long, the client default is 120 s (Host E2E 2026-11-25: Contao/Composer)
            $wait = max(self::LONG_OPS[$op] ?? 120, (int) ($args['timeoutSeconds'] ?? 0) + 30);
            $response = $this->http->request('POST', '/v1/ops', ['body' => $body, 'headers' => $headers, 'timeout' => $wait]);
            $status = $response->getStatusCode(false);
            $data = json_decode($response->getContent(false), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new NexusdException('nexusd.unavailable');
        }

        if (($data['ok'] ?? false) !== true) {
            throw new NexusdException($data['error']['code'] ?? 'nexusd.unavailable', $status, $data['error']['message'] ?? '');
        }

        return $data['result'] ?? [];
    }
}
