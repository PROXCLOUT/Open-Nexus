<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\Node;
use Symfony\Component\HttpClient\HttpClient;

final class HttpNexusdClients implements NexusdClients
{
    /** @var array<string, NexusdClient> by endpoint */
    private array $clients = [];

    public function __construct(private readonly Signer $signer, private readonly Actor $actor)
    {
    }

    public function for(Node $node): NexusdClientInterface
    {
        $url = $node->getEndpoint();

        return $this->clients[$url] ??= new NexusdClient(
            str_starts_with($url, 'unix://')
                ? HttpClient::create(['base_uri' => 'http://localhost', 'timeout' => 120, 'extra' => ['curl' => [CURLOPT_UNIX_SOCKET_PATH => substr($url, 7)]]])
                : HttpClient::create(['base_uri' => $url, 'timeout' => 120]),
            $this->signer,
            $this->actor,
        );
    }
}
