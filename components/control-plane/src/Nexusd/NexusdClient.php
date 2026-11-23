<?php

declare(strict_types=1);

namespace App\Nexusd;

use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class NexusdClient implements NexusdClientInterface
{
    private ?\OpenSSLAsymmetricKey $key = null;
    private readonly HttpClientInterface $http;

    /**
     * @param string $url     http://host:port or unix:///run/nexusd/nexusd.sock
     * @param string $keyPath PKCS#8 PEM private key (Ed25519), absolute or relative to the project
     */
    public function __construct(
        string $url,
        private readonly string $keyPath,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        $this->http = str_starts_with($url, 'unix://')
            ? HttpClient::create(['base_uri' => 'http://localhost', 'timeout' => 120, 'extra' => ['curl' => [CURLOPT_UNIX_SOCKET_PATH => substr($url, 7)]]])
            : HttpClient::create(['base_uri' => $url, 'timeout' => 120]);
    }

    public function call(string $op, array $args = [], ?string $requestId = null): array
    {
        $body = json_encode(
            ['requestId' => $requestId ?? (string) new Ulid(), 'op' => $op, 'args' => $args === [] ? new \stdClass() : $args],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        $timestamp = (string) time();
        openssl_sign($timestamp."\n".$body, $signature, $this->key(), 0);

        try {
            $response = $this->http->request('POST', '/v1/ops', [
                'body' => $body,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Nexus-Timestamp' => $timestamp,
                    'X-Nexus-Signature' => base64_encode($signature),
                ],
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

    private function key(): \OpenSSLAsymmetricKey
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $pem = @file_get_contents(Path::makeAbsolute($this->keyPath, $this->projectDir));
        $key = $pem === false ? false : openssl_pkey_get_private($pem);

        return $this->key = $key ?: throw new NexusdException('nexusd.key_missing');
    }
}
