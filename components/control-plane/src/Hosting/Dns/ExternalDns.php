<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

/**
 * A DNS provider with an HTTP API (Cloudflare): the provider-neutral interface behind `DnsBackend` (ADR-0025). The own PowerDNS is not behind it
 * (it is driven through nexusd, `DnsBackend`); Hetzner is not implemented yet (`dns.provider_unsupported`). Tests replace it with a fake.
 *
 * Every method throws {@see ProviderException} (message = problem code), never provider text. The token is passed per call and never stored here.
 */
interface ExternalDns
{
    /**
     * Checks the token without changing anything.
     *
     * @return list<array{name: string, ok: bool, code: string|null, detail: string|null}> checks `auth`, `permissions`, `zones`
     */
    public function verify(string $type, #[\SensitiveParameter] string $token, ?string $accountId): array;

    /**
     * Makes the RRsets of the provider equal to the given ones: each `name`+`type` replaces what the provider has (used for platform
     * records such as the wildcard of a server domain). Unchanged RRsets cause no write.
     *
     * @param list<array{name: string, type: string, ttl: int, records: list<string>, proxied?: bool|null}> $rrsets
     *
     * @throws \RuntimeException with the problem code as message (`dns.provider_auth_failed`, `dns.provider_unreachable`, `dns.provider_unsupported`)
     */
    public function setRrsets(string $type, #[\SensitiveParameter] string $token, string $zone, array $rrsets): void;

    /**
     * @param list<array{name: string, type: string}> $rrsets
     *
     * @throws \RuntimeException
     */
    public function deleteRrsets(string $type, #[\SensitiveParameter] string $token, string $zone, array $rrsets): void;

    /**
     * All zones of the account the token can see (all pages).
     *
     * @return list<ProviderZone>
     */
    public function zones(string $type, #[\SensitiveParameter] string $token, ?string $accountId): array;

    /** The zone of a name or `null` */
    public function findZone(string $type, #[\SensitiveParameter] string $token, string $name): ?ProviderZone;

    /** @throws ProviderException `dns.zone_not_at_provider` */
    public function zone(string $type, #[\SensitiveParameter] string $token, string $zoneId): ProviderZone;

    /** Creates a full zone in the account (the nameservers to set at the registrar are in the result) */
    public function createZone(string $type, #[\SensitiveParameter] string $token, string $accountId, string $name): ProviderZone;

    /**
     * All records of the zone (all pages), optionally of one name and type; only the types of `RecordData::TYPES`, the number of others is `$unsupported`.
     *
     * @return list<ProviderRecord>
     */
    public function listRecords(string $type, #[\SensitiveParameter] string $token, string $zoneId, ?int &$unsupported = null, ?string $name = null, ?string $recordType = null): array;

    /** Creates a record; an identical record that already exists is returned instead (idempotent for job retries) */
    public function createRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, ProviderRecord $record): ProviderRecord;

    public function updateRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, string $recordId, ProviderRecord $record): ProviderRecord;

    /** A record that is already gone is not an error */
    public function deleteRecord(string $type, #[\SensitiveParameter] string $token, string $zoneId, string $recordId): void;
}
