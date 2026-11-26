<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsProvider;
use App\Entity\DnsZone;
use App\Hosting\Platform;
use App\Job\JobFailure;
use App\Security\Secrets;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes zones and records to what stands behind a provider: the own PowerDNS (`dns.*` of nexusd on the primary node) or an HTTP API.
 * The records in the database are the desired state; nothing here reads them back except the status.
 */
final readonly class DnsBackend
{
    public const CHUNK = 100;

    public function __construct(
        private Platform $platform,
        private ExternalDns $external,
        private Secrets $secrets,
        #[Autowire('%env(NEXUS_BASE_DOMAIN)%')]
        private string $baseDomain,
    ) {
    }

    /** @return list<string> the nameservers a customer sets at the registrar */
    public function nameservers(DnsProvider $provider): array
    {
        return $provider->getNameservers() !== [] ? $provider->getNameservers() : (in_array($provider->getType(), ['powerdns-local'], true) ? ['ns1.'.$this->baseDomain, 'ns2.'.$this->baseDomain] : []);
    }

    /**
     * Creates or updates the zone at the provider.
     *
     * @return array{serial: int|null, dnssec: array<string, mixed>|null}
     */
    public function setZone(DnsZone $zone, bool $dnssec, ?string $requestId): array
    {
        $provider = $zone->getProvider();
        if (!$provider->isPowerDns()) {
            $this->requireApi($provider);

            return ['serial' => null, 'dnssec' => null];
        }
        $nameservers = $zone->getNameservers() ?: $this->nameservers($provider);
        $result = $this->platform->call($this->platform->node($provider->getPrimaryNodeId()), 'dns.zone.set', [
            'zone' => $zone->getDomain(), 'kind' => 'primary', 'nameservers' => $nameservers, 'soaContact' => 'hostmaster.'.$zone->getDomain(),
            'defaultTtl' => $provider->getDefaultTtl() ?? 3600, 'dnssec' => $dnssec,
        ], $requestId);

        return ['serial' => isset($result['serial']) ? (int) $result['serial'] : null, 'dnssec' => $result['dnssec'] ?? null];
    }

    public function deleteZone(DnsZone $zone, ?string $requestId): void
    {
        if ($zone->getProvider()->isPowerDns()) {
            $this->platform->call($this->platform->node($zone->getProvider()->getPrimaryNodeId()), 'dns.zone.delete', ['zone' => $zone->getDomain()], $requestId);
        }
    }

    /**
     * Replaces whole RRsets.
     *
     * @param list<array{name: string, type: string, ttl: int, records: list<string>, proxied?: bool|null}> $rrsets
     *
     * @return int|null the new serial
     */
    public function setRecords(DnsZone $zone, array $rrsets, ?string $requestId): ?int
    {
        $provider = $zone->getProvider();
        $serial = null;
        if ($provider->isPowerDns()) {
            foreach (array_chunk($rrsets, self::CHUNK) as $i => $chunk) {
                $serial = $this->platform->call($this->platform->node($provider->getPrimaryNodeId()), 'dns.record.set', ['zone' => $zone->getDomain(), 'rrsets' => array_map(static fn (array $r) => array_intersect_key($r, array_flip(['name', 'type', 'ttl', 'records'])), $chunk)], $requestId === null ? null : $requestId.'.'.$i)['serial'] ?? $serial;
            }

            return $serial === null ? null : (int) $serial;
        }
        if ($provider->getType() === 'manual') {
            return null; // display only: the customer sets the records at the registrar
        }
        $this->guard(fn () => $this->external->setRrsets($provider->getType(), $this->token($provider), $zone->getDomain(), $rrsets));

        return null;
    }

    /** @param list<array{name: string, type: string}> $rrsets */
    public function deleteRecords(DnsZone $zone, array $rrsets, ?string $requestId): ?int
    {
        $provider = $zone->getProvider();
        $serial = null;
        if ($provider->isPowerDns()) {
            foreach (array_chunk($rrsets, self::CHUNK) as $i => $chunk) {
                $serial = $this->platform->call($this->platform->node($provider->getPrimaryNodeId()), 'dns.record.delete', ['zone' => $zone->getDomain(), 'rrsets' => $chunk], $requestId === null ? null : $requestId.'.'.$i)['serial'] ?? $serial;
            }

            return $serial === null ? null : (int) $serial;
        }
        if ($provider->getType() === 'manual') {
            return null;
        }
        $this->guard(fn () => $this->external->deleteRrsets($provider->getType(), $this->token($provider), $zone->getDomain(), $rrsets));

        return null;
    }

    /**
     * State of the zone on the primary and the secondaries (`dns.zone.status`).
     *
     * @return list<array<string, mixed>> `DnsZoneNodeSync`
     */
    public function status(DnsZone $zone): array
    {
        $provider = $zone->getProvider();
        if (!$provider->isPowerDns()) {
            return [];
        }
        $nodes = [];
        $targets = [['primary', $provider->getPrimaryNodeId()]];
        foreach ($provider->getSecondaryNodeIds() as $id) {
            $targets[] = ['secondary', $id];
        }
        foreach ($targets as [$role, $id]) {
            $node = $this->platform->node($id);
            $entry = $this->platform->call($node, 'dns.zone.status', ['zone' => $zone->getDomain()])['zones'][0] ?? null;
            $lag = $entry['lagSeconds'] ?? null;
            $nodes[] = [
                'nodeId' => $node->getId(), 'role' => $role, 'serial' => isset($entry['serial']) ? (int) $entry['serial'] : null,
                'status' => $entry === null ? 'failed' : ($lag !== null && $lag > 300 ? 'lagging' : 'in_sync'), 'lagSeconds' => $lag, 'lastSyncAt' => $entry['lastTransferAt'] ?? $entry['lastNotifyAt'] ?? null,
            ];
        }

        return $nodes;
    }

    /** Checks of a provider: token, permissions, zones; for the own PowerDNS the cell and the secondaries. @return list<array{name: string, ok: bool, code: string|null, detail: string|null}> */
    public function test(DnsProvider $provider): array
    {
        if ($provider->isPowerDns()) {
            $checks = [];
            foreach ([$provider->getPrimaryNodeId(), ...$provider->getSecondaryNodeIds()] as $i => $id) {
                $cells = $this->platform->call($this->platform->node($id), 'platform.cell.status', ['role' => 'dns'])['cells'] ?? [];
                $ok = $cells !== [] && in_array($cells[0]['health'] ?? 'ok', ['ok', 'healthy'], true);
                $checks[] = ['name' => $i === 0 ? 'cell' : 'secondaries', 'ok' => $ok, 'code' => $ok ? null : 'dns.cell_missing', 'detail' => null];
            }

            return $checks;
        }
        if ($provider->getApiToken() === null) {
            return [['name' => 'auth', 'ok' => false, 'code' => 'dns.provider_auth_failed', 'detail' => null]];
        }

        return $this->external->verify($provider->getType(), $this->token($provider), $provider->getAccountId());
    }

    private function requireApi(DnsProvider $provider): void
    {
        $provider->getType() === 'manual' || $provider->getApiToken() !== null || throw new JobFailure('dns.provider_auth_failed');
    }

    private function token(DnsProvider $provider): string
    {
        return $provider->getApiToken() === null ? throw new JobFailure('dns.provider_auth_failed') : $this->secrets->decrypt($provider->getApiToken());
    }

    private function guard(\Closure $call): void
    {
        try {
            $call();
        } catch (\RuntimeException $e) {
            throw new JobFailure(str_starts_with($e->getMessage(), 'dns.') ? $e->getMessage() : 'dns.provider_unreachable', retryable: $e->getMessage() === 'dns.provider_unreachable');
        }
    }
}
