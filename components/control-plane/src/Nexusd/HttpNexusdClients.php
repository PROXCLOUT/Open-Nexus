<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Node;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The local node over its socket (or loopback); every worker over the relay (`nexus-relay`, `/v1/nodes/{nodeId}/ops`, ADR-0029): p-panel has no
 * connection to a worker and no key for one, the relay holds the transport key and takes its targets only from the list of admitted nodes.
 */
final class HttpNexusdClients implements NexusdClients
{
    /** @var array<string, NexusdClient> by endpoint (local) or node id (worker) */
    private array $clients = [];

    public function __construct(
        private readonly Signer $signer,
        private readonly Actor $actor,
        #[Autowire('%env(RELAY_URL)%')]
        private readonly string $relayUrl = '',
        private readonly ?\App\Module\Modules $modules = null,
    ) {
    }

    public function for(Node $node): NexusdClientInterface
    {
        if (!$node->isLocal()) {
            $this->relayUrl !== '' || throw new NexusdException('nexusd.unavailable', 0, 'relay_not_configured');

            return $this->clients['relay:'.$node->getId()] ??= new NexusdClient(
                HttpClient::create(['base_uri' => rtrim($this->relayUrl, '/'), 'timeout' => 150, 'max_redirects' => 0] + TlsFloor::ownEndpoint($this->relayUrl)),
                $this->signer,
                $this->actor,
                boundNodeId: $node->getId(),
                gate: function (string $op) use ($node): void {
                    ApiSkew::guard($node, $op); // MN-32: a worker too far behind gets the basic operations only
                    $this->modules?->guardOp($op);
                },
            );
        }
        $url = $node->getEndpoint();

        return $this->clients[$url] ??= new NexusdClient(
            str_starts_with($url, 'unix://')
                ? HttpClient::create(['base_uri' => 'http://localhost', 'timeout' => 120, 'bindto' => substr($url, 7)]) // a path in `bindto` is a unix socket; Symfony 8 refuses CURLOPT_UNIX_SOCKET_PATH in extra.curl (real VPS 2026-12-03: every call failed as nexusd.unavailable)
                : HttpClient::create(['base_uri' => $url, 'timeout' => 120] + TlsFloor::ownEndpoint($url)), // https to the local nexusd (dev): TLS 1.3 minimum
            $this->signer,
            $this->actor,
            gate: $this->modules === null ? null : fn (string $op) => $this->modules->guardOp($op),
        );
    }
}
