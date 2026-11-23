<?php

declare(strict_types=1);

namespace App\Nexusd;

/** Typed host operations, see contracts/nexusd-ops.md. The only way PHP touches the host. */
interface NexusdClientInterface
{
    /**
     * @param array<string, mixed> $args
     * @param string|null          $requestId deterministic id (max 64 chars) makes a retry idempotent in nexusd; reads may omit it
     *
     * @return array<string, mixed> the `result` object
     *
     * @throws NexusdException
     */
    public function call(string $op, array $args = [], ?string $requestId = null): array;
}
