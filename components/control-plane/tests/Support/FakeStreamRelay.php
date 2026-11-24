<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Hosting\Stream\StreamRelay;

/** Stream relay double: off by default (the signed links of the earlier stage), `$enabled = true` records what would be registered. */
final class FakeStreamRelay implements StreamRelay
{
    public bool $enabled = false;
    public bool $down = false;

    /** @var list<array{kind: string, node: string, ticket: string, maxBytes: int, fileName: string, token: string}> */
    public array $registered = [];

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function register(Node $node, string $kind, string $ticket, int $maxBytes = 0, string $fileName = ''): string
    {
        $this->down && throw new ProblemException(502, 'relay.unavailable');
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->registered[] = ['kind' => $kind, 'node' => $node->getEndpoint(), 'ticket' => $ticket, 'maxBytes' => $maxBytes, 'fileName' => $fileName, 'token' => $token];

        return $token;
    }
}
