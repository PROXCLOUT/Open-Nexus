<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A stateful stand-in for the Cloudflare API v4 behind a `MockHttpClient` (never the network): zones, DNS records and tunnel configurations with the
 * answer shapes of the real service (`success`, `errors`, `result`, `result_info` with pages, quoted TXT content, SRV/CAA `data`, error codes 81057/81058)
 * and scripted failures (`queue`: 429 with `Retry-After`, 5xx, transport errors, 401).
 */
final class FakeCloudflareApi
{
    public string $validToken = 'cf-token-valid';
    /** Page size ceiling of every list (small, so the tests meet several pages) */
    public int $pageSize = 2;
    /** @var array<string, array{id: string, name: string, status: string, name_servers: list<string>, account: array{id: string}}> */
    public array $zones = [];
    /** @var array<string, array<string, array<string, mixed>>> zone id => record id => wire record */
    public array $records = [];
    /** @var array<string, array<string, mixed>> tunnel id => ['name' => …, 'account' => …, 'status' => …, 'config' => ['ingress' => […]]] */
    public array $tunnels = [];
    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|null, auth: string}> */
    public array $log = [];
    /** @var list<int|string> scripted answers for the next calls, consumed in order: an HTTP status (429 → `Retry-After: 1`) or `transport` */
    public array $queue = [];
    private int $seq = 0;

    public function client(): MockHttpClient
    {
        return new MockHttpClient($this->handle(...));
    }

    /** @return array<string, mixed> */
    public function addZone(string $name, string $status = 'active', string $account = 'acc1'): array
    {
        $id = 'z'.str_pad((string) (++$this->seq), 31, '0', STR_PAD_LEFT);

        return $this->zones[$id] = ['id' => $id, 'name' => $name, 'status' => $status, 'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], 'account' => ['id' => $account]];
    }

    /** @param array<string, mixed> $record wire fields (`type`, `name`, `content`, …) @return array<string, mixed> */
    public function addRecord(string $zoneId, array $record): array
    {
        $id = 'r'.str_pad((string) (++$this->seq), 31, '0', STR_PAD_LEFT);

        return $this->records[$zoneId][$id] = $record + ['id' => $id, 'ttl' => 1, 'proxied' => false, 'comment' => null];
    }

    public function addTunnel(string $id, string $name, string $account = 'acc1', string $status = 'healthy'): void
    {
        $this->tunnels[$id] = ['id' => $id, 'name' => $name, 'account' => $account, 'status' => $status, 'config' => ['ingress' => [['service' => 'http_status:404']]]];
    }

    public function count(string $method, string $pathPattern): int
    {
        return count(array_filter($this->log, static fn (array $c) => $c['method'] === $method && preg_match($pathPattern, $c['path']) === 1));
    }

    private function handle(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url);
        $path = preg_replace('#^/client/v4#', '', (string) $parts['path']);
        parse_str((string) ($parts['query'] ?? ''), $query);
        $body = isset($options['body']) && is_string($options['body']) && $options['body'] !== '' ? json_decode($options['body'], true) : null;
        $auth = '';
        foreach ($options['normalized_headers']['authorization'] ?? [] as $h) {
            $auth = (string) preg_replace('/^Authorization: Bearer /i', '', $h);
        }
        $this->log[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'auth' => $auth];

        $scripted = array_shift($this->queue);
        if ($scripted === 'transport') {
            throw new \Symfony\Component\HttpClient\Exception\TransportException('connection reset');
        }
        if (is_int($scripted)) {
            return $this->error($scripted, 1000 + $scripted, 'scripted', $scripted === 429 ? ['Retry-After: 1'] : []);
        }
        if ($auth !== $this->validToken) {
            return $this->error(403, 10000, 'Authentication error');
        }

        return $this->route($method, $path, $query, $body);
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $body */
    private function route(string $method, string $path, array $query, ?array $body): MockResponse
    {
        if (preg_match('#^/(user|accounts/[^/]+)/tokens/verify$#', $path) === 1) {
            return $this->ok(['id' => 'tok', 'status' => 'active']);
        }
        if ($path === '/zones' && $method === 'GET') {
            $rows = array_values(array_filter($this->zones, static fn (array $z) => (!isset($query['name']) || $z['name'] === $query['name']) && (!isset($query['account.id']) || $z['account']['id'] === $query['account.id'])));

            return $this->page($rows, $query);
        }
        if ($path === '/zones' && $method === 'POST') {
            $account = (string) ($body['account']['id'] ?? '');
            $zone = $this->addZone((string) $body['name'], 'pending', $account);

            return $this->ok($zone);
        }
        if (preg_match('#^/zones/([^/]+)$#', $path, $m) === 1) {
            return isset($this->zones[$m[1]]) ? $this->ok($this->zones[$m[1]]) : $this->error(404, 1001, 'Zone not found');
        }
        if (preg_match('#^/zones/([^/]+)/dns_records(?:/([^/]+))?$#', $path, $m) === 1) {
            return $this->dns($method, $m[1], $m[2] ?? null, $query, $body);
        }
        if (preg_match('#^/accounts/([^/]+)/cfd_tunnel$#', $path, $m) === 1) {
            $rows = array_values(array_map(static fn (array $t) => ['id' => $t['id'], 'name' => $t['name'], 'status' => $t['status'], 'account_tag' => $t['account']], array_filter($this->tunnels, static fn (array $t) => $t['account'] === $m[1])));

            return $this->page($rows, $query);
        }
        if (preg_match('#^/accounts/([^/]+)/cfd_tunnel/([^/]+)(?:/(configurations))?$#', $path, $m) === 1) {
            $t = $this->tunnels[$m[2]] ?? null;
            if ($t === null || $t['account'] !== $m[1]) {
                return $this->error(404, 1003, 'Tunnel not found');
            }
            if (($m[3] ?? null) === null) {
                return $this->ok(['id' => $t['id'], 'name' => $t['name'], 'status' => $t['status']]);
            }
            if ($method === 'PUT') {
                $this->tunnels[$m[2]]['config'] = $body['config'] ?? ['ingress' => []];
            }

            return $this->ok(['tunnel_id' => $t['id'], 'version' => 1, 'config' => $this->tunnels[$m[2]]['config']]);
        }

        return $this->error(404, 7003, 'No route');
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $body */
    private function dns(string $method, string $zoneId, ?string $recordId, array $query, ?array $body): MockResponse
    {
        if (!isset($this->zones[$zoneId])) {
            return $this->error(404, 1001, 'Zone not found');
        }
        if ($recordId === null && $method === 'GET') {
            $rows = array_values(array_filter($this->records[$zoneId] ?? [], static fn (array $r) => (!isset($query['name']) || $r['name'] === $query['name']) && (!isset($query['type']) || $r['type'] === $query['type'])));

            return $this->page(array_map($this->wire(...), $rows), $query);
        }
        if ($recordId === null && $method === 'POST') {
            $new = $this->normalize($body ?? []);
            foreach ($this->records[$zoneId] ?? [] as $r) {
                if ($r['name'] === $new['name'] && $r['type'] === $new['type']) {
                    if (($r['content'] ?? null) === ($new['content'] ?? null) && ($r['data'] ?? null) === ($new['data'] ?? null)) {
                        return $this->error(400, 81058, 'An identical record already exists.');
                    }
                    if ($r['type'] === 'CNAME' || $new['type'] === 'CNAME') {
                        return $this->error(400, 81053, 'CNAME conflict');
                    }
                }
                if ($r['name'] === $new['name'] && ($r['type'] === 'CNAME') !== ($new['type'] === 'CNAME')) {
                    return $this->error(400, 81053, 'A CNAME record cannot coexist with other records of the same name.');
                }
            }

            return $this->ok($this->wire($this->addRecord($zoneId, $new)));
        }
        if (!isset($this->records[$zoneId][(string) $recordId])) {
            return $this->error(404, 81044, 'Record does not exist.');
        }
        if ($method === 'PUT') {
            $this->records[$zoneId][$recordId] = ['id' => $recordId] + $this->normalize($body ?? []);

            return $this->ok($this->wire($this->records[$zoneId][$recordId]));
        }
        if ($method === 'DELETE') {
            unset($this->records[$zoneId][$recordId]);

            return $this->ok(['id' => $recordId]);
        }

        return $this->error(405, 7000, 'Method not allowed');
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function normalize(array $body): array
    {
        $body['name'] = strtolower((string) ($body['name'] ?? ''));
        if (($body['proxied'] ?? false) === true) {
            $body['ttl'] = 1;
        }
        if (($body['type'] ?? '') === 'TXT') {
            $body['content'] = '"'.trim((string) $body['content'], '"').'"'; // Cloudflare returns TXT quoted
        }
        if (($body['comment'] ?? '') === '') {
            $body['comment'] = null;
        }

        return $body + ['ttl' => 1, 'proxied' => false];
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function wire(array $r): array
    {
        if (isset($r['data']['target'])) {
            $r['content'] = sprintf('%d %d %s', $r['data']['weight'], $r['data']['port'], $r['data']['target']);
        }

        return $r;
    }

    /** @param list<array<string, mixed>> $rows @param array<string, mixed> $query */
    private function page(array $rows, array $query): MockResponse
    {
        $per = min((int) ($query['per_page'] ?? 20), $this->pageSize);
        $page = max(1, (int) ($query['page'] ?? 1));

        return new MockResponse(json_encode([
            'success' => true, 'errors' => [], 'messages' => [],
            'result' => array_slice($rows, ($page - 1) * $per, $per),
            'result_info' => ['page' => $page, 'per_page' => $per, 'count' => count(array_slice($rows, ($page - 1) * $per, $per)), 'total_count' => count($rows), 'total_pages' => max(1, (int) ceil(count($rows) / $per))],
        ]), ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']]);
    }

    /** @param array<string, mixed>|list<mixed> $result */
    private function ok(array $result): MockResponse
    {
        return new MockResponse(json_encode(['success' => true, 'errors' => [], 'messages' => [], 'result' => $result]), ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']]);
    }

    /** @param list<string> $headers */
    private function error(int $status, int $code, string $message, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode(['success' => false, 'errors' => [['code' => $code, 'message' => $message]], 'messages' => [], 'result' => null]), ['http_code' => $status, 'response_headers' => ['Content-Type: application/json', ...$headers]]);
    }
}
