<?php

declare(strict_types=1);

namespace App\Nexusd;

use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Signed (Ed25519) typed operations against ONE nexusd instance, see contracts/nexusd-ops.md. */
final class NexusdClient implements NexusdClientInterface
{
    public function __construct(private readonly HttpClientInterface $http, private readonly Signer $signer, private readonly Actor $actor)
    {
    }

    public function call(string $op, array $args = [], ?string $requestId = null, ?array $approval = null): array
    {
        $body = json_encode(
            ['requestId' => $requestId ?? (string) new Ulid(), 'op' => $op, 'args' => $args === [] ? new \stdClass() : $args, 'approval' => $approval],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        $timestamp = (string) time();
        $actor = $this->actor->current();
        $signature = $this->signer->sign($timestamp."\n".$actor."\n".$body);

        try {
            $response = $this->http->request('POST', '/v1/ops', [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json', 'X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor, 'X-Nexus-Signature' => $signature],
            ]);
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

    public function events(int $after, int $limit = 500): array
    {
        $uri = '/v1/events?after='.max(0, $after).'&limit='.max(1, min(1000, $limit));
        $timestamp = (string) time();
        $actor = 'system:ingest';
        try {
            $response = $this->http->request('GET', $uri, ['headers' => ['X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor, 'X-Nexus-Signature' => $this->signer->sign($timestamp."\n".$actor."\n".$uri)]]);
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
}
