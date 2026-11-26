<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsProvider;
use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Job\JobFailure;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the records of a zone to a provider with an HTTP API (Cloudflare), record by record by the provider's id (ADR-0025).
 *
 * - Idempotent: a record without a known id is first looked up by its data (a retried job adopts what an earlier attempt created).
 * - Foreign records are never touched: only ids in `DnsZone::managedProviderIds` (created, adopted or taken over by this platform) are deleted.
 * - A record that was applied before and is gone at the provider is **not** silently re-created (that is drift, `reconcile` reports it);
 *   a record that was applied and now differs at the provider is not overwritten either: only locally changed (`pending`/`failed`) records are written.
 */
final readonly class ProviderSync
{
    public function __construct(private EntityManagerInterface $em, private ExternalDns $external, private Secrets $secrets)
    {
    }

    /** Does this provider keep records by id behind an HTTP API (so the record-level path applies, not RRset replace)? */
    public function handles(DnsProvider $provider): bool
    {
        return $provider->getType() === 'cloudflare';
    }

    public function token(DnsProvider $provider): string
    {
        return $provider->getApiToken() === null ? throw new ProviderException('dns.provider_auth_failed') : $this->secrets->decrypt($provider->getApiToken());
    }

    /** The zone at the provider: looked up by id, else by name; created when the provider account is known (`accountId`) and the zone is missing */
    public function ensureZone(DnsZone $zone): ProviderZone
    {
        $provider = $zone->getProvider();
        $token = $this->token($provider);
        if ($zone->getProviderZoneId() !== null) {
            $found = $this->external->zone($provider->getType(), $token, $zone->getProviderZoneId());
        } else {
            $found = $this->external->findZone($provider->getType(), $token, $zone->getDomain())
                ?? ($provider->getAccountId() === null ? throw new ProviderException('dns.zone_not_at_provider') : $this->external->createZone($provider->getType(), $token, $provider->getAccountId(), $zone->getDomain()));
        }
        $zone->setProviderZone($found->id, $found->status, $found->nameservers);

        return $found;
    }

    public function zoneId(DnsZone $zone): string
    {
        return $zone->getProviderZoneId() ?? $this->ensureZone($zone)->id;
    }

    /**
     * Brings the RRset `name`+`type` at the provider in line with the local records (which may be none: then only records of this platform are removed).
     *
     * @param list<DnsRecord> $local
     */
    public function pushRrset(DnsZone $zone, string $name, string $type, array $local): void
    {
        $provider = $zone->getProvider();
        $token = $this->token($provider);
        $zoneId = $this->zoneId($zone);
        $remote = $this->external->listRecords($provider->getType(), $token, $zoneId, $unsupported, $name, $type);
        $byId = [];
        foreach ($remote as $r) {
            $byId[$r->id] = $r;
        }
        $claimed = [];

        foreach ($local as $record) {
            $want = ProviderRecord::fromRecord($record);
            $match = $this->match($record, $want, $remote, $byId, $claimed);
            if ($match === null) {
                if ($record->getState() === 'applied' && $record->getProviderRecordId() !== null) {
                    $record->setDrift('missing'); // deleted at the provider on purpose or by mistake: reported, not re-created
                    continue;
                }
                $created = $this->external->createRecord($provider->getType(), $token, $zoneId, $want);
                $claimed[$created->id] = true;
                $zone->manageProviderId((string) $created->id);
                $record->synced((string) $created->id);
                continue;
            }
            $claimed[$match->id] = true;
            $zone->manageProviderId((string) $match->id);
            if ($record->getState() === 'applied') {
                $match->equals($want) ? $record->synced((string) $match->id) : $record->setDrift('changed'); // not overwritten
                continue;
            }
            $match->equals($want) || $this->external->updateRecord($provider->getType(), $token, $zoneId, (string) $match->id, $want);
            $record->synced((string) $match->id);
        }

        foreach ($remote as $r) {
            if (!isset($claimed[$r->id]) && in_array($r->id, $zone->getManagedProviderIds(), true)) {
                $this->external->deleteRecord($provider->getType(), $token, $zoneId, (string) $r->id); // ours, and no local record wants it any more
                $zone->releaseProviderId((string) $r->id);
            }
        }
    }

    /** Deletes one record of this platform at the provider (by its id) */
    public function deleteById(DnsZone $zone, string $providerRecordId): void
    {
        $this->external->deleteRecord($zone->getProvider()->getType(), $this->token($zone->getProvider()), $this->zoneId($zone), $providerRecordId);
        $zone->releaseProviderId($providerRecordId);
    }

    /**
     * Runs a provider call for a job: a provider error becomes a `JobFailure` with the problem code (retryable for outages and rate limits)
     * and is remembered on the zone (`lastSyncError`, shown in the panel); success clears it.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    public function guard(DnsZone $zone, \Closure $call): mixed
    {
        try {
            $result = $call();
            $zone->setLastSyncError(null);

            return $result;
        } catch (ProviderException $e) {
            $zone->setLastSyncError($e->getMessage());
            $this->em->flush();
            throw new JobFailure($e->getMessage(), $e->providerCode === null ? [] : ['providerCode' => $e->providerCode], $e->retryable());
        } catch (\RuntimeException $e) {
            throw new JobFailure(str_starts_with($e->getMessage(), 'dns.') ? $e->getMessage() : 'dns.provider_unreachable');
        }
    }

    /**
     * @param list<ProviderRecord>         $remote
     * @param array<string, ProviderRecord> $byId
     * @param array<string, true>          $claimed
     */
    private function match(DnsRecord $record, ProviderRecord $want, array $remote, array $byId, array $claimed): ?ProviderRecord
    {
        $id = $record->getProviderRecordId();
        if ($id !== null && isset($byId[$id]) && !isset($claimed[$id])) {
            return $byId[$id];
        }
        foreach ($remote as $r) {
            if (!isset($claimed[$r->id]) && $r->sameData($want)) {
                return $r;
            }
        }

        return null;
    }
}
