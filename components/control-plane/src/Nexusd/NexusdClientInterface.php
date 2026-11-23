<?php

declare(strict_types=1);

namespace App\Nexusd;

/** Typed host operations, see contracts/nexusd-ops.md. The only way PHP touches the host. */
interface NexusdClientInterface
{
    /**
     * @param array<string, mixed>      $args
     * @param string|null               $requestId deterministic id (max 64 chars) makes a retry idempotent in nexusd; reads may omit it
     * @param array<string, mixed>|null $approval  second signature (passkey assertion) for destructive operations, forwarded unchanged: nexusd verifies it itself
     *
     * @return array<string, mixed> the `result` object
     *
     * @throws NexusdException
     */
    public function call(string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array;

    /**
     * The event stream of the node's own audit chain (`GET /v1/events?after=<seq>`, actor `system:ingest`).
     *
     * @return array{events: list<array<string, mixed>>, lastSeq: int, headHash: string}
     *
     * @throws NexusdException
     */
    public function events(int $after, int $limit = 500): array;
}
