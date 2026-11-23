<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

/** A DNS provider with an HTTP API (Cloudflare). Tests replace it with a fake; Hetzner is not implemented yet (`dns.provider_unsupported`). */
interface ExternalDns
{
    /**
     * Checks the token without changing anything.
     *
     * @return list<array{name: string, ok: bool, code: string|null, detail: string|null}> checks `auth`, `permissions`, `zones`
     */
    public function verify(string $type, string $token, ?string $accountId): array;

    /**
     * Makes the RRsets of the provider equal to the given ones: each `name`+`type` replaces what the provider has.
     *
     * @param list<array{name: string, type: string, ttl: int, records: list<string>, proxied?: bool|null}> $rrsets
     *
     * @throws \RuntimeException with the problem code as message (`dns.provider_auth_failed`, `dns.provider_unreachable`, `dns.provider_unsupported`)
     */
    public function setRrsets(string $type, string $token, string $zone, array $rrsets): void;

    /**
     * @param list<array{name: string, type: string}> $rrsets
     *
     * @throws \RuntimeException
     */
    public function deleteRrsets(string $type, string $token, string $zone, array $rrsets): void;
}
