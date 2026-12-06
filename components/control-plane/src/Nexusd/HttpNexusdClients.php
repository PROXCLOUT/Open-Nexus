<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Node;
use Symfony\Component\HttpClient\HttpClient;

final class HttpNexusdClients implements NexusdClients
{
    /** @var array<string, NexusdClient> by endpoint */
    private array $clients = [];

    public function __construct(private readonly Signer $signer, private readonly Actor $actor, private readonly ?\App\Module\Modules $modules = null)
    {
    }

    public function for(Node $node): NexusdClientInterface
    {
        $url = $node->getEndpoint();

        return $this->clients[$url] ??= new NexusdClient(
            str_starts_with($url, 'unix://')
                ? HttpClient::create(['base_uri' => 'http://localhost', 'timeout' => 120, 'bindto' => substr($url, 7)]) // a path in `bindto` is a unix socket; Symfony 8 refuses CURLOPT_UNIX_SOCKET_PATH in extra.curl (real VPS 2026-12-03: every call failed as nexusd.unavailable)
                : HttpClient::create(['base_uri' => $url, 'timeout' => 120] + TlsFloor::ownEndpoint($url)), // https to a worker nexusd: TLS 1.3 minimum (both ends are ours)
            $this->signer,
            $this->actor,
            null,
            $this->modules === null ? null : fn (string $op) => $this->modules->guardOp($op),
        );
    }
}
