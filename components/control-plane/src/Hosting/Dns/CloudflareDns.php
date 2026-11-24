<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Cloudflare API v4 (zone DNS token with `Zone:DNS:Edit`). The token travels only in the request header and is never logged. */
final readonly class CloudflareDns implements ExternalDns
{
    private const BASE = 'https://api.cloudflare.com/client/v4';

    public function __construct(private HttpClientInterface $http)
    {
    }

    public function verify(string $type, string $token, ?string $accountId): array
    {
        if ($type !== 'cloudflare') {
            return [['name' => 'auth', 'ok' => false, 'code' => 'dns.provider_unsupported', 'detail' => $type]];
        }
        try {
            $verify = $this->get($token, '/user/tokens/verify');
        } catch (\RuntimeException $e) {
            return [['name' => 'auth', 'ok' => false, 'code' => $e->getMessage(), 'detail' => null]];
        }
        $zones = $this->get($token, '/zones?per_page=1');

        return [
            ['name' => 'auth', 'ok' => ($verify['result']['status'] ?? '') === 'active', 'code' => null, 'detail' => null],
            ['name' => 'zones', 'ok' => $zones['success'] ?? false, 'code' => null, 'detail' => null],
        ];
    }

    public function setRrsets(string $type, string $token, string $zone, array $rrsets): void
    {
        $zoneId = $this->zoneId($type, $token, $zone);
        foreach ($rrsets as $rrset) {
            $this->clear($token, $zoneId, $rrset['name'], $rrset['type']);
            foreach ($rrset['records'] as $data) {
                $body = ['type' => $rrset['type'], 'name' => $rrset['name'], 'ttl' => $rrset['ttl'], 'content' => $data, 'proxied' => (bool) ($rrset['proxied'] ?? false)];
                if ($rrset['type'] === 'MX' && preg_match('/^(\d+) (.+)$/', $data, $m) === 1) {
                    $body = ['content' => $m[2], 'priority' => (int) $m[1]] + $body;
                }
                $this->request($token, 'POST', "/zones/{$zoneId}/dns_records", $body);
            }
        }
    }

    public function deleteRrsets(string $type, string $token, string $zone, array $rrsets): void
    {
        $zoneId = $this->zoneId($type, $token, $zone);
        foreach ($rrsets as $rrset) {
            $this->clear($token, $zoneId, $rrset['name'], $rrset['type']);
        }
    }

    private function zoneId(string $type, string $token, string $zone): string
    {
        $type === 'cloudflare' || throw new \RuntimeException('dns.provider_unsupported');
        $found = $this->get($token, '/zones?name='.rawurlencode($zone));

        return $found['result'][0]['id'] ?? throw new \RuntimeException('dns.provider_unreachable');
    }

    private function clear(string $token, string $zoneId, string $name, string $type): void
    {
        $existing = $this->get($token, "/zones/{$zoneId}/dns_records?name=".rawurlencode($name).'&type='.rawurlencode($type));
        foreach ($existing['result'] ?? [] as $record) {
            $this->request($token, 'DELETE', "/zones/{$zoneId}/dns_records/".$record['id']);
        }
    }

    /** @return array<string, mixed> */
    private function get(string $token, string $path): array
    {
        return $this->request($token, 'GET', $path);
    }

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array<string, mixed>
     */
    private function request(string $token, string $method, string $path, ?array $json = null): array
    {
        try {
            $response = $this->http->request($method, self::BASE.$path, ['auth_bearer' => $token, 'timeout' => 10] + ($json === null ? [] : ['json' => $json]));
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (\Throwable) {
            throw new \RuntimeException('dns.provider_unreachable');
        }
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException('dns.provider_auth_failed');
        }
        $status >= 400 && throw new \RuntimeException('dns.provider_unreachable');

        return $data;
    }
}
