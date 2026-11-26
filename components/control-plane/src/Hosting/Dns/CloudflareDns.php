<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Hosting\Dns\Tunnel\ProviderTunnel;
use App\Hosting\Dns\Tunnel\TunnelApi;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Cloudflare API v4 (ADR-0025). Least-privilege API token (`Zone:Read`, `DNS:Edit`, for zone creation `Zone:Edit`), never the Global API Key.
 *
 * - The token travels only in the `Authorization` header; it is not part of any exception, log line or return value.
 * - Zones are addressed by id. Lists are read page by page (bounded).
 * - Writes are per record by id; a create that meets "record already exists" returns the existing record, so a retried job never duplicates.
 * - Transient errors (connection, timeout, 5xx, 429) are retried up to {@see self::RETRIES} times with backoff (0.5 s, 1 s, 2 s, at 429 the
 *   `Retry-After` of the answer, at most 10 s); after that {@see ProviderException} `dns.provider_unreachable` or `dns.provider_rate_limited`.
 */
final readonly class CloudflareDns implements ExternalDns, TunnelApi
{
    public const BASE = 'https://api.cloudflare.com/client/v4';
    public const RETRIES = 3;
    private const MAX_PAGES = 200;
    /** Cloudflare error codes for "record already exists" / "identical record exists" */
    private const DUPLICATE = [81057, 81058];

    /** @param \Closure(int): void|null $sleep microseconds; tests pass a recorder so nothing waits */
    public function __construct(private HttpClientInterface $http, private ?\Closure $sleep = null)
    {
    }

    public function verify(string $type, #[\SensitiveParameter] string $token, ?string $accountId): array
    {
        if ($type !== 'cloudflare') {
            return [['name' => 'auth', 'ok' => false, 'code' => 'dns.provider_unsupported', 'detail' => $type]];
        }
        try {
            try {
                $verify = $this->call($token, 'GET', $accountId !== null ? "/accounts/{$accountId}/tokens/verify" : '/user/tokens/verify');
            } catch (ProviderException $e) {
                if ($accountId === null || $e->getMessage() === 'dns.provider_unreachable') {
                    throw $e;
                }
                $verify = $this->call($token, 'GET', '/user/tokens/verify'); // a user-owned token is not valid under /accounts/…
            }
        } catch (ProviderException $e) {
            return [['name' => 'auth', 'ok' => false, 'code' => $e->getMessage() === 'dns.zone_not_at_provider' ? 'dns.provider_auth_failed' : $e->getMessage(), 'detail' => $e->providerCode === null ? null : (string) $e->providerCode]];
        }
        $checks = [['name' => 'auth', 'ok' => ($verify['result']['status'] ?? '') === 'active', 'code' => ($verify['result']['status'] ?? '') === 'active' ? null : 'dns.provider_auth_failed', 'detail' => null]];
        try {
            $this->call($token, 'GET', '/zones', query: ['per_page' => 1]);
            $checks[] = ['name' => 'zones', 'ok' => true, 'code' => null, 'detail' => null];
        } catch (ProviderException $e) {
            $checks[] = ['name' => 'zones', 'ok' => false, 'code' => $e->getMessage(), 'detail' => null];
        }

        return $checks;
    }

    public function zones(string $type, #[\SensitiveParameter] string $token, ?string $accountId): array
    {
        $this->supported($type);
        $zones = [];
        foreach ($this->pages($token, '/zones', ['per_page' => 50] + ($accountId === null ? [] : ['account.id' => $accountId])) as $row) {
            $zones[] = $this->zoneOf($row);
        }

        return $zones;
    }

    public function findZone(string $type, #[\SensitiveParameter] string $token, string $name): ?ProviderZone
    {
        $this->supported($type);
        $found = $this->call($token, 'GET', '/zones', query: ['name' => strtolower($name), 'per_page' => 1]);

        return isset($found['result'][0]) ? $this->zoneOf($found['result'][0]) : null;
    }

    public function zone(string $type, #[\SensitiveParameter] string $token, string $zoneId): ProviderZone
    {
        $this->supported($type);

        return $this->zoneOf($this->call($token, 'GET', '/zones/'.rawurlencode($zoneId))['result'] ?? []);
    }

    public function createZone(string $type, #[\SensitiveParameter] string $token, string $accountId, string $name): ProviderZone
    {
        $this->supported($type);

        return $this->zoneOf($this->call($token, 'POST', '/zones', ['name' => strtolower($name), 'account' => ['id' => $accountId], 'type' => 'full'])['result'] ?? []);
    }

    public function listRecords(string $type, #[\SensitiveParameter] string $token, string $zoneId, ?int &$unsupported = null, ?string $name = null, ?string $recordType = null): array
    {
        $this->supported($type);
        $unsupported = 0;
        $out = [];
        $query = ['per_page' => 500] + ($name === null ? [] : ['name' => strtolower($name)]) + ($recordType === null ? [] : ['type' => $recordType]);
        foreach ($this->pages($token, '/zones/'.rawurlencode($zoneId).'/dns_records', $query) as $row) {
            if (!in_array($row['type'] ?? '', RecordData::TYPES, true)) {
                ++$unsupported;
                continue;
            }
            $out[] = $this->recordOf($row);
        }

        return $out;
    }

    public function createRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, ProviderRecord $record): ProviderRecord
    {
        $this->supported($type);
        try {
            return $this->recordOf($this->call($token, 'POST', '/zones/'.rawurlencode($zoneId).'/dns_records', $this->wire($record))['result'] ?? []);
        } catch (ProviderException $e) {
            if (in_array($e->providerCode, self::DUPLICATE, true)) {
                foreach ($this->listRecords($type, $token, $zoneId, $ignored, $record->name, $record->type) as $existing) {
                    if ($existing->sameData($record)) {
                        return $existing;
                    }
                }
            }
            throw $e;
        }
    }

    public function updateRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, string $recordId, ProviderRecord $record): ProviderRecord
    {
        $this->supported($type);

        return $this->recordOf($this->call($token, 'PUT', '/zones/'.rawurlencode($zoneId).'/dns_records/'.rawurlencode($recordId), $this->wire($record))['result'] ?? []);
    }

    public function deleteRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, string $recordId): void
    {
        $this->supported($type);
        try {
            $this->call($token, 'DELETE', '/zones/'.rawurlencode($zoneId).'/dns_records/'.rawurlencode($recordId));
        } catch (ProviderException $e) {
            if ($e->getMessage() !== 'dns.zone_not_at_provider') { // 404: already gone
                throw $e;
            }
        }
    }

    public function setRrsets(string $type, #[\SensitiveParameter] string $token, string $zone, array $rrsets): void
    {
        $zoneId = $this->zoneIdOf($type, $token, $zone);
        foreach ($rrsets as $rrset) {
            $desired = [];
            foreach ($rrset['records'] as $data) {
                $desired[] = $this->fromData($rrset['name'], $rrset['type'], $data, (int) $rrset['ttl'], $rrset['proxied'] ?? null);
            }
            $remote = $this->listRecords($type, $token, $zoneId, $ignored, $rrset['name'], $rrset['type']);
            $free = [];
            foreach ($remote as $have) {
                $free[(string) $have->id] = $have;
            }
            $open = [];
            foreach ($desired as $want) { // 1. what is there already (no write when the attributes are equal)
                $match = null;
                foreach ($free as $have) {
                    if ($have->sameData($want)) {
                        $match = $have;
                        break;
                    }
                }
                if ($match === null) {
                    $open[] = $want;
                    continue;
                }
                unset($free[(string) $match->id]);
                $match->equals($want) || $this->updateRecord($type, $token, $zoneId, (string) $match->id, $want);
            }
            foreach ($open as $want) { // 2. a changed value reuses a left-over record (a CNAME cannot exist twice), else it is created
                $reuse = array_shift($free);
                $reuse === null ? $this->createRecord($type, $token, $zoneId, $want) : $this->updateRecord($type, $token, $zoneId, (string) $reuse->id, $want);
            }
            foreach ($free as $have) { // 3. what nobody wants any more
                $this->deleteRecord($type, $token, $zoneId, (string) $have->id);
            }
        }
    }

    public function deleteRrsets(string $type, #[\SensitiveParameter] string $token, string $zone, array $rrsets): void
    {
        $zoneId = $this->zoneIdOf($type, $token, $zone);
        foreach ($rrsets as $rrset) {
            foreach ($this->listRecords($type, $token, $zoneId, $ignored, $rrset['name'], $rrset['type']) as $have) {
                $this->deleteRecord($type, $token, $zoneId, (string) $have->id);
            }
        }
    }

    // ───────────── tunnels (`Account:Cloudflare Tunnel` token permissions) ─────────────

    public function tunnels(string $type, #[\SensitiveParameter] string $token, string $accountId): array
    {
        $this->supported($type);
        $out = [];
        foreach ($this->pages($token, '/accounts/'.rawurlencode($accountId).'/cfd_tunnel', ['per_page' => 50, 'is_deleted' => 'false']) as $row) {
            isset($row['id']) || throw new ProviderException('dns.provider_rejected');
            $out[] = new ProviderTunnel((string) $row['id'], (string) ($row['name'] ?? ''), in_array($row['status'] ?? '', ['healthy', 'degraded', 'down', 'inactive'], true) ? $row['status'] : 'unknown');
        }

        return $out;
    }

    public function tunnelConfiguration(string $type, #[\SensitiveParameter] string $token, string $accountId, string $tunnelId): array
    {
        $this->supported($type);
        $answer = $this->call($token, 'GET', $this->tunnelPath($accountId, $tunnelId).'/configurations');
        $config = $answer['result']['config'] ?? null;

        return is_array($config) ? $config : [];
    }

    public function putTunnelConfiguration(string $type, #[\SensitiveParameter] string $token, string $accountId, string $tunnelId, array $config): void
    {
        $this->supported($type);
        $this->call($token, 'PUT', $this->tunnelPath($accountId, $tunnelId).'/configurations', ['config' => $config]);
    }

    private function tunnelPath(string $accountId, string $tunnelId): string
    {
        return '/accounts/'.rawurlencode($accountId).'/cfd_tunnel/'.rawurlencode($tunnelId);
    }

    // ───────────── wire format ─────────────

    /** @return array<string, mixed> */
    private function wire(ProviderRecord $r): array
    {
        $body = ['type' => $r->type, 'name' => $r->name, 'ttl' => $r->proxied === true ? 1 : max(1, $r->ttl), 'comment' => $r->comment ?? ''];
        in_array($r->type, ['A', 'AAAA', 'CNAME'], true) && $body['proxied'] = $r->proxied === true;
        switch ($r->type) {
            case 'SRV':
                $body['data'] = ['priority' => (int) $r->priority, 'weight' => (int) $r->weight, 'port' => (int) $r->port, 'target' => $r->value];
                break;
            case 'CAA':
                preg_match('/^(\d+) (\S+) "(.*)"$/', $r->value, $m) === 1 || throw new ProviderException('dns.provider_rejected');
                $body['data'] = ['flags' => (int) $m[1], 'tag' => $m[2], 'value' => $m[3]];
                break;
            case 'MX':
                $body += ['content' => $r->value, 'priority' => (int) $r->priority];
                break;
            default:
                $body['content'] = $r->value;
        }

        return $body;
    }

    /** @param array<string, mixed> $row */
    private function recordOf(array $row): ProviderRecord
    {
        $type = (string) ($row['type'] ?? '');
        $data = is_array($row['data'] ?? null) ? $row['data'] : [];
        $content = (string) ($row['content'] ?? '');
        [$value, $priority, $weight, $port] = match ($type) {
            'SRV' => [(string) ($data['target'] ?? $content), (int) ($data['priority'] ?? $row['priority'] ?? 0), (int) ($data['weight'] ?? 0), (int) ($data['port'] ?? 0)],
            'CAA' => [sprintf('%d %s "%s"', (int) ($data['flags'] ?? 0), (string) ($data['tag'] ?? 'issue'), (string) ($data['value'] ?? '')), null, null, null],
            'MX' => [$content, (int) ($row['priority'] ?? 0), null, null],
            'TXT' => [self::unquote($content), null, null, null],
            default => [$content, null, null, null],
        };
        $proxiable = in_array($type, ['A', 'AAAA', 'CNAME'], true);

        return new ProviderRecord(isset($row['id']) ? (string) $row['id'] : null, strtolower((string) ($row['name'] ?? '')), $type, self::clean($type, $value), (int) ($row['ttl'] ?? 1), $priority, $weight, $port, $proxiable ? (bool) ($row['proxied'] ?? false) : null, ($row['comment'] ?? null) === '' ? null : ($row['comment'] ?? null));
    }

    /** TXT data comes back quoted, long texts in several quoted parts */
    private static function unquote(string $content): string
    {
        if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $content, $parts) > 0 && trim(preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '', $content) ?? '') === '') {
            return implode('', array_map(static fn (string $p) => stripslashes($p), $parts[1]));
        }

        return $content;
    }

    private static function clean(string $type, string $value): string
    {
        return in_array($type, ['CNAME', 'NS', 'MX', 'SRV'], true) ? strtolower(rtrim($value, '.')) : $value;
    }

    /** One data string of an RRset (`setRrsets`: plain values, MX `10 host`, SRV `1 2 3 host`, TXT in quotes) → record */
    private function fromData(string $name, string $type, string $data, int $ttl, ?bool $proxied): ProviderRecord
    {
        $priority = $weight = $port = null;
        $value = $data;
        if ($type === 'MX' && preg_match('/^(\d+) (\S+)$/', $data, $m) === 1) {
            [$priority, $value] = [(int) $m[1], $m[2]];
        } elseif ($type === 'SRV' && preg_match('/^(\d+) (\d+) (\d+) (\S+)$/', $data, $m) === 1) {
            [$priority, $weight, $port, $value] = [(int) $m[1], (int) $m[2], (int) $m[3], $m[4]];
        } elseif ($type === 'TXT') {
            $value = self::unquote($data);
        }

        return new ProviderRecord(null, $name, $type, self::clean($type, $value), $ttl, $priority, $weight, $port, in_array($type, ['A', 'AAAA', 'CNAME'], true) ? (bool) $proxied : null);
    }

    /** @param array<string, mixed> $row */
    private function zoneOf(array $row): ProviderZone
    {
        isset($row['id'], $row['name']) || throw new ProviderException('dns.zone_not_at_provider');
        $status = match ((string) ($row['status'] ?? '')) {
            'pending' => 'pending',
            'initializing' => 'initializing',
            'active' => 'active',
            default => 'disabled', // moved, deactivated, deleted
        };

        return new ProviderZone((string) $row['id'], strtolower((string) $row['name']), $status, array_values(array_map('strval', $row['name_servers'] ?? [])), isset($row['account']['id']) ? (string) $row['account']['id'] : null);
    }

    private function zoneIdOf(string $type, #[\SensitiveParameter] string $token, string $zone): string
    {
        return ($this->findZone($type, $token, $zone) ?? throw new ProviderException('dns.zone_not_at_provider'))->id;
    }

    private function supported(string $type): void
    {
        $type === 'cloudflare' || throw new \RuntimeException('dns.provider_unsupported');
    }

    // ───────────── transport ─────────────

    /**
     * @param array<string, mixed> $query
     *
     * @return \Generator<int, array<string, mixed>> the `result` rows of all pages
     */
    private function pages(#[\SensitiveParameter] string $token, string $path, array $query): \Generator
    {
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->call($token, 'GET', $path, query: $query + ['page' => $page]);
            foreach ($answer['result'] ?? [] as $row) {
                yield $row;
            }
            $total = (int) ($answer['result_info']['total_pages'] ?? 1);
            if ($page >= $total || ($answer['result'] ?? []) === []) {
                return;
            }
        }
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, mixed>      $query
     *
     * @return array<string, mixed>
     */
    private function call(#[\SensitiveParameter] string $token, string $method, string $path, ?array $json = null, array $query = []): array
    {
        $options = ['auth_bearer' => $token, 'timeout' => 10, 'max_redirects' => 0] + ($json === null ? [] : ['json' => $json]) + ($query === [] ? [] : ['query' => $query]);
        for ($attempt = 0;; ++$attempt) {
            $status = 0;
            $data = [];
            $retryAfter = null;
            try {
                $response = $this->http->request($method, self::BASE.$path, $options);
                $status = $response->getStatusCode();
                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
                try {
                    $data = $response->toArray(false);
                } catch (\Throwable) {
                    $data = [];
                }
            } catch (\Throwable) {
                $status = 0; // connection, TLS, timeout: transient
            }
            if ($status >= 200 && $status < 300 && ($data['success'] ?? true) !== false) {
                return $data;
            }
            $transient = $status === 0 || $status === 429 || $status >= 500;
            if ($transient && $attempt < self::RETRIES) {
                $this->wait($status === 429 ? $this->retryAfter($retryAfter, $attempt) : 500_000 * (2 ** $attempt));
                continue;
            }
            $code = isset($data['errors'][0]['code']) ? (int) $data['errors'][0]['code'] : null;
            throw new ProviderException(match (true) {
                $status === 429 => 'dns.provider_rate_limited',
                $status === 0 || $status >= 500 => 'dns.provider_unreachable',
                $status === 401 || $status === 403 => 'dns.provider_auth_failed',
                $status === 404 => 'dns.zone_not_at_provider',
                default => 'dns.provider_rejected',
            }, $code);
        }
    }

    private function retryAfter(?string $header, int $attempt): int
    {
        $seconds = $header !== null && ctype_digit($header) ? (int) $header : 2 ** $attempt;

        return min(10, max(0, $seconds)) * 1_000_000;
    }

    private function wait(int $microseconds): void
    {
        $this->sleep === null ? usleep($microseconds) : ($this->sleep)($microseconds);
    }
}
