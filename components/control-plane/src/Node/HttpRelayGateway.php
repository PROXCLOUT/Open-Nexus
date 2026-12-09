<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Node;
use App\Nexusd\Actor;
use App\Nexusd\NexusdException;
use App\Nexusd\Signer;
use App\Nexusd\TlsFloor;
use App\Nexusd\WorkerResponses;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Talks to the loopback listener of `nexus-relay` (RELAY_URL); signed like every call to a node. */
final class HttpRelayGateway implements RelayGateway
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly Signer $signer,
        private readonly Actor $actor,
        #[Autowire('%env(RELAY_URL)%')]
        private readonly string $url,
    ) {
    }

    public function transportKeys(): array
    {
        $data = $this->request('GET', '/v1/transport-key', null, null);
        $keys = $data['keys'] ?? null;
        $fingerprint = $data['fingerprint'] ?? null;
        if (!is_array($keys) || !array_is_list($keys) || $keys === [] || count($keys) > 8 || !is_string($fingerprint) || !self::validKeys($keys) || KeySets::fingerprint($keys) !== $fingerprint) {
            throw new NexusdException('nexusd.unavailable', 0, 'invalid_response');
        }

        return ['keys' => $keys, 'fingerprint' => $fingerprint];
    }

    public function joinProof(Node $node, string $checkValue): array
    {
        $data = $this->request('POST', '/v1/nodes/'.$node->getId().'/join-proof', json_encode(['checkValue' => $checkValue], JSON_THROW_ON_ERROR), $node->getId());
        $keys = $data['keys'] ?? null;
        $fingerprint = $data['fingerprint'] ?? null;
        $valid = $data['proofValid'] ?? null;
        if (!is_bool($valid) || !is_array($keys) || !array_is_list($keys) || count($keys) > 8 || !is_string($fingerprint)) {
            throw new NexusdException('nexusd.unavailable', 0, 'invalid_response');
        }
        if ($valid && (!self::validKeys($keys) || $keys === [] || KeySets::fingerprint($keys) !== $fingerprint)) {
            throw new NexusdException('nexusd.unavailable', 0, 'invalid_response'); // the fingerprint is OUR computation over the keys, never the worker's word
        }

        return ['keys' => $valid ? $keys : [], 'fingerprint' => $valid ? $fingerprint : '', 'proofValid' => $valid];
    }

    public function rekeyProof(Node $node): array
    {
        $data = $this->request('POST', '/v1/nodes/'.$node->getId().'/rekey-proof', '{}', $node->getId());

        return self::proofAnswer($data);
    }

    public function transfer(Node $source, Node $target, array $export, string $ticket): void
    {
        $body = json_encode([
            'source' => self::end($source), 'exportId' => $export['exportId'], 'transferToken' => $export['transferToken'],
            'target' => self::end($target), 'ticket' => $ticket, 'sha256' => $export['sha256'], 'sizeBytes' => (int) $export['sizeBytes'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->request('POST', '/v1/transfers', $body, null, true, 7200); // a move streams the whole cell: up to two hours
    }

    /** How the relay names an end of a move: the local node by its socket, a worker by its id (address and key come from the relay's own list) */
    private static function end(Node $node): string
    {
        return $node->isLocal() ? \App\Hosting\Stream\HttpStreamRelay::nodeAddress($node->getEndpoint()) : 'node:'.$node->getId();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{keys: list<string>, fingerprint: string, proofValid: bool}
     */
    private static function proofAnswer(array $data): array
    {
        $keys = $data['keys'] ?? null;
        $fingerprint = $data['fingerprint'] ?? null;
        $valid = $data['proofValid'] ?? null;
        if (!is_bool($valid) || !is_array($keys) || !array_is_list($keys) || count($keys) > 8 || !is_string($fingerprint)) {
            throw new NexusdException('nexusd.unavailable', 0, 'invalid_response');
        }
        if ($valid && (!self::validKeys($keys) || $keys === [] || KeySets::fingerprint($keys) !== $fingerprint)) {
            throw new NexusdException('nexusd.unavailable', 0, 'invalid_response');
        }

        return ['keys' => $valid ? $keys : [], 'fingerprint' => $valid ? $fingerprint : '', 'proofValid' => $valid];
    }

    /** @param list<mixed> $keys {Ed25519, ML-DSA-65} sets (MN-40) */
    private static function validKeys(array $keys): bool
    {
        return KeySets::validSet($keys);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?string $body, ?string $nodeId, bool $sign = false, int $timeout = 20): array
    {
        $this->url !== '' || throw new NexusdException('nexusd.unavailable', 0, 'relay_not_configured');
        $headers = ['Content-Type' => 'application/json'];
        if ($nodeId !== null || $sign) {
            $timestamp = (string) time();
            $actor = $this->actor->current();
            $bound = $nodeId === null ? [] : ['X-Nexus-Node' => $nodeId];
            // HP-08: X-Nexus-Signature and, with the ML-DSA-65 key, X-Nexus-Signature-PQ over the same bytes (Signer::headers)
            $headers += ['X-Nexus-Timestamp' => $timestamp, 'X-Nexus-Actor' => $actor] + $this->signer->headers($timestamp."\n".$actor."\n".($nodeId === null ? '' : 'node:'.$nodeId."\n").$body) + $bound;
        }
        try {
            $response = $this->http->request($method, rtrim($this->url, '/').$path, ['headers' => $headers, 'body' => $body ?? '', 'timeout' => $timeout, 'max_redirects' => 0] + TlsFloor::ownEndpoint($this->url));
            $status = $response->getStatusCode(false);
            $content = $response->getContent(false);
        } catch (\Throwable) {
            throw new NexusdException('nexusd.unavailable');
        }
        if ($status === 200 && strlen($content) <= 65536) { // success: the fields themselves (`{keys, fingerprint, proofValid}`), optionally wrapped as `{ok:true,result:{…}}`
            $plain = json_decode($content, true, 8);
            if (is_array($plain) && !array_is_list($plain) && ($plain['ok'] ?? true) === true) {
                return is_array($plain['result'] ?? null) ? $plain['result'] : $plain;
            }
        }
        $data = WorkerResponses::decode($content); // errors: `{ok:false,error:{code}}`, validated strictly
        throw new NexusdException($data['ok'] ? 'nexusd.unavailable' : $data['error']['code'], $status, $data['ok'] ? 'invalid_response' : $data['error']['message']);
    }
}
