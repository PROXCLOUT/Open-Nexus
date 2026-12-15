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
    /** @var \Closure(): int nanoseconds, monotonic (tests move it) */
    private readonly \Closure $clock;

    /**
     * @param string|null $boundNodeId set for a worker reached over the relay (ADR-0029): the id of the node row, bound into every signature (the worker
     *                                 knows it from its join file); the answers are then validated as foreign input (`WorkerResponses`)
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly Signer $signer,
        private readonly Actor $actor,
        ?\Closure $clock = null,
        private readonly ?string $boundNodeId = null,
        /** refuses an operation of a switched-off module (throws), see `Module\Modules::guardOp` */
        private readonly ?\Closure $gate = null,
    ) {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
        $this->nodeId = $boundNodeId;
    }

    private function opsPath(): string
    {
        return $this->boundNodeId === null ? '/v1/ops' : '/v1/nodes/'.$this->boundNodeId.'/ops';
    }

    public function call(string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        $this->gate === null || ($this->gate)($op);
        $requestId ??= (string) new Ulid();
        if ($op === 'node.info' && $this->boundNodeId === null) {
            return $this->send($op, $args, $requestId, $approval, null);
        }
        try {
            return $this->send($op, $args, $requestId, $approval, $this->nodeId());
        } catch (NexusdException $e) {
            if ($e->errorCode !== 'auth.node_mismatch' || $this->boundNodeId !== null) {
                throw $e;
            }
            $this->nodeId = null; // the node has a new identity (re-installed): learn it again, once
        }

        return $this->send($op, $args, $requestId, $approval, $this->nodeId());
    }

    public function events(int $after, int $limit = 500): array
    {
        $limit = max(1, min(1000, $limit));
        $uri = '/v1/events?after='.max(0, $after).'&limit='.$limit; // what the worker sees; signed as such
        $nodeId = $this->nodeId();
        $timestamp = (string) time();
        $actor = 'system:ingest';
        $headers = ['X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor] + $this->signer->headers(self::material($timestamp, $actor, $nodeId).$uri);
        $nodeId === null || $headers['X-Nexus-Node'] = $nodeId;
        try {
            $response = $this->http->request('GET', $this->boundNodeId === null ? $uri : '/v1/nodes/'.$this->boundNodeId.'/events?after='.max(0, $after).'&limit='.$limit, ['headers' => $headers]);
            $status = $response->getStatusCode(false);
            $content = $response->getContent(false);
            $data = $this->boundNodeId === null ? json_decode($content, true, flags: JSON_THROW_ON_ERROR) : WorkerResponses::decode($content);
        } catch (\Throwable) {
            throw new NexusdException('nexusd.unavailable');
        }
        if (($data['ok'] ?? false) !== true) {
            throw new NexusdException($data['error']['code'] ?? 'nexusd.unavailable', $status, $data['error']['message'] ?? '');
        }

        if ($this->boundNodeId !== null) { // a worker's batch is checked for shape before the audit ingest looks at the chain
            return WorkerResponses::events($data, $limit);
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

    /** nexusd ends every operation after 140 s (`opTimeout`): what runs into it is told apart from a plain backend error. */
    public const OP_TIMEOUT = 'nexusd.op_timeout';
    private const OP_LIMIT_SECONDS = 138;

    private function tooLong(int $begun): bool
    {
        return (($this->clock)() - $begun) / 1e9 >= self::OP_LIMIT_SECONDS;
    }

    private function send(string $op, array $args, string $requestId, ?array $approval, ?string $nodeId): array
    {
        $body = json_encode(
            ['requestId' => $requestId, 'op' => $op, 'args' => $args === [] ? new \stdClass() : $args, 'approval' => $approval],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        $timestamp = (string) time();
        $actor = $this->actor->current();
        $headers = ['Content-Type' => 'application/json', 'X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor] + $this->signer->headers(self::material($timestamp, $actor, $nodeId).$body);
        $nodeId === null || $headers['X-Nexus-Node'] = $nodeId;

        $begun = ($this->clock)();
        try {
            // nexusd answers when the work is done: ops with a run time of their own (store scripts) wait that long, the client default is 120 s (Host E2E 2026-11-25: Contao/Composer)
            $wait = max(self::LONG_OPS[$op] ?? 120, $op === 'store.script.start' ? 0 : (int) ($args['timeoutSeconds'] ?? 0) + 30); // start returns at once: the script runs detached
            $response = $this->http->request('POST', $this->opsPath(), ['body' => $body, 'headers' => $headers, 'timeout' => $wait]);
            $status = $response->getStatusCode(false);
            $content = $response->getContent(false);
            $data = $this->boundNodeId === null ? json_decode($content, true, flags: JSON_THROW_ON_ERROR) : WorkerResponses::decode($content);
        } catch (\Throwable) {
            throw $this->tooLong($begun) ? new NexusdException(self::OP_TIMEOUT, 0, 'the operation ran into the time limit of nexusd') : new NexusdException('nexusd.unavailable');
        }

        if (($data['ok'] ?? false) !== true) {
            $code = (string) ($data['error']['code'] ?? 'nexusd.unavailable');
            // nexusd cuts every operation at 140 s (server write timeout 150 s) and answers a generic backend.error: a clear error of its own
            $code === 'backend.error' && $this->tooLong($begun) && $code = self::OP_TIMEOUT;

            throw new NexusdException($code, $status, $data['error']['message'] ?? '', is_array($data['error']['params'] ?? null) ? $data['error']['params'] : []);
        }

        return $data['result'] ?? [];
    }
}
