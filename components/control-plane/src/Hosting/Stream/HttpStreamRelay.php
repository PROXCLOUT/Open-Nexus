<?php

declare(strict_types=1);

namespace App\Hosting\Stream;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Nexusd\Actor;
use App\Nexusd\Signer;
use App\Nexusd\TlsFloor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Registers streams at the relay with an Ed25519-signed request (same scheme as nexusd: `ts \n actor \n body`). */
final class HttpStreamRelay implements StreamRelay
{
    public function __construct(
        #[Autowire('%env(RELAY_URL)%')]
        private readonly string $url,
        private readonly Signer $signer,
        private readonly Actor $actor,
        private readonly HttpClientInterface $http,
    ) {
    }

    public function enabled(): bool
    {
        return $this->url !== '';
    }

    public function register(Node $node, string $kind, string $ticket, int $maxBytes = 0, string $fileName = ''): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $body = json_encode([
            'kind' => $kind,
            'tokenHash' => hash('sha256', $token),
            'node' => self::nodeAddress($node->getEndpoint()),
            'ticket' => $ticket,
            'maxBytes' => $maxBytes,
            'fileName' => $fileName,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $actor = $this->actor->current();

        try {
            $response = $this->http->request('POST', rtrim($this->url, '/').'/v1/streams', [
                'body' => $body,
                'timeout' => 10,
                // https relay (behind our edge): TLS 1.3 minimum; the default relay URL is plain loopback http
                ...TlsFloor::ownEndpoint($this->url),
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Nexus-Timestamp' => $timestamp,
                    'X-Nexus-Actor' => $actor,
                    'X-Nexus-Signature' => $this->signer->sign($timestamp."\n".$actor."\n".$body),
                ],
            ]);
            $status = $response->getStatusCode();
        } catch (\Throwable) {
            throw new ProblemException(502, 'relay.unavailable');
        }
        $status === 200 || throw new ProblemException(502, 'relay.unavailable');

        return $token;
    }

    /** The address of nexusd the way the relay takes it: `http://ip:port` or `unix:/path` (the control plane's own endpoint syntax is `unix:///path`). */
    public static function nodeAddress(string $endpoint): string
    {
        return str_starts_with($endpoint, 'unix://') ? 'unix:'.substr($endpoint, 7) : rtrim($endpoint, '/');
    }
}
