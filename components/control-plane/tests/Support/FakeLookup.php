<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Hosting\Dns\ExternalDns;
use App\Hosting\Dns\Lookup;
use App\Hosting\Dns\ProviderException;
use App\Hosting\Dns\ProviderRecord;
use App\Hosting\Dns\ProviderZone;
use App\Hosting\Dns\Tunnel\ProviderTunnel;
use App\Hosting\Dns\Tunnel\TunnelApi;

/** Public DNS (`Lookup`) and the HTTP API of DNS providers (`ExternalDns`) as one test double. */
final class FakeLookup implements Lookup, ExternalDns, TunnelApi
{
    /** @var array<string, list<string>> domain => nameservers */
    public array $ns = [];
    /** @var array<string, list<string>> "name|TYPE" => data */
    public array $records = [];
    /** @var array<string, list<array<string, mixed>>> zone => written rrsets */
    public array $written = [];
    /** @var list<array{string, string}> deleted [zone, "name|type"] */
    public array $deleted = [];
    /** token => error code (`dns.provider_auth_failed`) */
    public array $rejectedTokens = [];

    /** @var array<string, ProviderZone> name => zone at the provider (an unknown name is created on demand while `autoCreateZones`) */
    public array $zones = [];
    public bool $autoCreateZones = true;
    /** @var array<string, array<string, ProviderRecord>> zone id => record id => record, the "real" state at the provider */
    public array $remote = [];
    /** The next write call fails once with this problem code (`dns.provider_unreachable`, `dns.provider_rate_limited`, …) */
    public ?string $failNext = null;
    /** @var list<string> every write call in order: `create name|type`, `update …`, `delete …` */
    public array $calls = [];
    private int $seq = 0;

    public function nameservers(string $domain): array
    {
        return $this->ns[$domain] ?? [];
    }

    public function records(string $name, string $type): array
    {
        return $this->records[$name.'|'.$type] ?? [];
    }

    /** @var array<string, list<string>> ip => PTR host names */
    public array $ptr = [];

    public function ptr(string $ip): array
    {
        return $this->ptr[$ip] ?? [];
    }

    public function verify(string $type, #[\SensitiveParameter] string $token, ?string $accountId): array
    {
        $code = $this->rejectedTokens[$token] ?? null;

        return [['name' => 'auth', 'ok' => $code === null, 'code' => $code, 'detail' => null], ['name' => 'zones', 'ok' => $code === null, 'code' => null, 'detail' => null]];
    }

    public function setRrsets(string $type, #[\SensitiveParameter] string $token, string $zone, array $rrsets): void
    {
        $type === 'cloudflare' || throw new \RuntimeException('dns.provider_unsupported');
        $this->written[$zone] = [...($this->written[$zone] ?? []), ...$rrsets];
    }

    public function deleteRrsets(string $type, #[\SensitiveParameter] string $token, string $zone, array $rrsets): void
    {
        foreach ($rrsets as $r) {
            $this->deleted[] = [$zone, $r['name'].'|'.$r['type']];
        }
    }

    // ───────────── record-level provider API (in memory) ─────────────

    public function zones(string $type, #[\SensitiveParameter] string $token, ?string $accountId): array
    {
        $this->reject($token);

        return array_values($this->zones);
    }

    public function findZone(string $type, #[\SensitiveParameter] string $token, string $name): ?ProviderZone
    {
        $this->reject($token);

        return $this->zones[$name] ?? ($this->autoCreateZones ? $this->makeZone($name, 'active') : null);
    }

    public function zone(string $type, #[\SensitiveParameter] string $token, string $zoneId): ProviderZone
    {
        $this->reject($token);
        foreach ($this->zones as $z) {
            if ($z->id === $zoneId) {
                return $z;
            }
        }

        throw new ProviderException('dns.zone_not_at_provider');
    }

    public function createZone(string $type, #[\SensitiveParameter] string $token, string $accountId, string $name): ProviderZone
    {
        $this->fail();
        $this->calls[] = 'createZone '.$name;

        return $this->makeZone($name, 'pending', $accountId);
    }

    public function makeZone(string $name, string $status, ?string $accountId = null): ProviderZone
    {
        return $this->zones[$name] = new ProviderZone('zone'.str_pad((string) (count($this->zones) + 1), 28, '0', STR_PAD_LEFT), $name, $status, ['ada.ns.cloudflare.example', 'bob.ns.cloudflare.example'], $accountId);
    }

    /** A record that "already exists at the provider" (made by hand there) */
    public function seed(string $zoneName, ProviderRecord $record): ProviderRecord
    {
        $zone = $this->zones[$zoneName] ?? $this->makeZone($zoneName, 'active');
        $stored = new ProviderRecord('rec'.++$this->seq, $record->name, $record->type, $record->value, $record->ttl, $record->priority, $record->weight, $record->port, $record->proxied, $record->comment);

        return $this->remote[$zone->id][$stored->id] = $stored;
    }

    public function listRecords(string $type, #[\SensitiveParameter] string $token, string $zoneId, ?int &$unsupported = null, ?string $name = null, ?string $recordType = null): array
    {
        $this->reject($token);
        $unsupported = 0;

        return array_values(array_filter($this->remote[$zoneId] ?? [], static fn (ProviderRecord $r) => ($name === null || $r->name === $name) && ($recordType === null || $r->type === $recordType)));
    }

    public function createRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, ProviderRecord $record): ProviderRecord
    {
        $this->fail();
        foreach ($this->remote[$zoneId] ?? [] as $existing) {
            if ($existing->sameData($record)) {
                return $existing;
            }
        }
        $this->calls[] = 'create '.$record->name.'|'.$record->type;
        $stored = $this->seed($this->zoneName($zoneId), $record);
        $this->written[$this->zoneName($zoneId)][] = ['name' => $record->name, 'type' => $record->type, 'ttl' => $record->ttl, 'records' => [$record->value], 'proxied' => $record->proxied];

        return $stored;
    }

    public function updateRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, string $recordId, ProviderRecord $record): ProviderRecord
    {
        $this->fail();
        isset($this->remote[$zoneId][$recordId]) || throw new ProviderException('dns.zone_not_at_provider');
        $this->calls[] = 'update '.$record->name.'|'.$record->type;

        return $this->remote[$zoneId][$recordId] = new ProviderRecord($recordId, $record->name, $record->type, $record->value, $record->ttl, $record->priority, $record->weight, $record->port, $record->proxied, $record->comment);
    }

    public function deleteRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, string $recordId): void
    {
        $this->fail();
        $r = $this->remote[$zoneId][$recordId] ?? null;
        unset($this->remote[$zoneId][$recordId]);
        if ($r !== null) {
            $this->calls[] = 'delete '.$r->name.'|'.$r->type;
            $this->deleted[] = [$this->zoneName($zoneId), $r->name.'|'.$r->type];
        }
    }

    // ───────────── tunnels (in memory) ─────────────

    /** @var array<string, array{name: string, status: string, config: array<string, mixed>}> tunnel uuid => state at the provider */
    public array $tunnels = [];

    public function addTunnel(string $uuid, string $name, string $status = 'healthy'): void
    {
        $this->tunnels[$uuid] = ['name' => $name, 'status' => $status, 'config' => ['ingress' => [['service' => 'http_status:404']]]];
    }

    public function tunnels(string $type, #[\SensitiveParameter] string $token, string $accountId): array
    {
        $this->reject($token);

        return array_map(static fn (string $id, array $t) => new ProviderTunnel($id, $t['name'], $t['status']), array_keys($this->tunnels), array_values($this->tunnels));
    }

    public function tunnelConfiguration(string $type, #[\SensitiveParameter] string $token, string $accountId, string $tunnelId): array
    {
        $this->reject($token);

        return $this->tunnels[$tunnelId]['config'] ?? throw new ProviderException('dns.zone_not_at_provider');
    }

    public function putTunnelConfiguration(string $type, #[\SensitiveParameter] string $token, string $accountId, string $tunnelId, array $config): void
    {
        $this->fail();
        isset($this->tunnels[$tunnelId]) || throw new ProviderException('dns.zone_not_at_provider');
        $this->calls[] = 'putTunnelConfiguration '.$tunnelId;
        $this->tunnels[$tunnelId]['config'] = $config;
    }

    private function zoneName(string $zoneId): string
    {
        foreach ($this->zones as $name => $z) {
            if ($z->id === $zoneId) {
                return $name;
            }
        }

        throw new ProviderException('dns.zone_not_at_provider');
    }

    private function reject(#[\SensitiveParameter] string $token): void
    {
        $code = $this->rejectedTokens[$token] ?? null;
        $code === null || throw new ProviderException($code);
    }

    private function fail(): void
    {
        if ($this->failNext !== null) {
            $code = $this->failNext;
            $this->failNext = null;
            throw new ProviderException($code);
        }
    }
}
