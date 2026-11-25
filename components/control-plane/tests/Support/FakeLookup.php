<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Hosting\Dns\ExternalDns;
use App\Hosting\Dns\Lookup;

/** Public DNS (`Lookup`) and the HTTP API of DNS providers (`ExternalDns`) as one test double. */
final class FakeLookup implements Lookup, ExternalDns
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

    public function verify(string $type, string $token, ?string $accountId): array
    {
        $code = $this->rejectedTokens[$token] ?? null;

        return [['name' => 'auth', 'ok' => $code === null, 'code' => $code, 'detail' => null], ['name' => 'zones', 'ok' => $code === null, 'code' => null, 'detail' => null]];
    }

    public function setRrsets(string $type, string $token, string $zone, array $rrsets): void
    {
        $type === 'cloudflare' || throw new \RuntimeException('dns.provider_unsupported');
        $this->written[$zone] = [...($this->written[$zone] ?? []), ...$rrsets];
    }

    public function deleteRrsets(string $type, string $token, string $zone, array $rrsets): void
    {
        foreach ($rrsets as $r) {
            $this->deleted[] = [$zone, $r['name'].'|'.$r['type']];
        }
    }
}
