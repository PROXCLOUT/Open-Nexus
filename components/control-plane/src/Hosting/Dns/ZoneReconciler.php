<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Compares the desired state of a zone (our records) with what the provider really holds and records the difference (ADR-0025 §2).
 *
 * `reconcile` changes only our own bookkeeping: unknown provider records are taken over as origin `external` (never deleted or overwritten at the
 * provider, never touched by templates), differences are marked as `drift` (`missing`, `changed`). Writing a local value to the provider
 * is a separate, explicit act (`resolveDnsRecordDrift` with `overwrite`).
 */
final readonly class ZoneReconciler
{
    public function __construct(private EntityManagerInterface $em, private ProviderSync $sync, private ExternalDns $external, private ZoneRecords $records)
    {
    }

    /** @return array{imported: int, drift: int, matched: int, unsupported: int} */
    public function reconcile(DnsZone $zone): array
    {
        $provider = $zone->getProvider();
        $token = $this->sync->token($provider);
        $found = $this->sync->ensureZone($zone); // also refreshes status and nameservers
        $compared = $this->compare($zone, $token);
        $matched = 0;

        foreach ($compared['pairs'] as [$record, $remote]) {
            if (in_array($record->getState(), ['pending', 'failed'], true)) {
                continue; // a local change waits to be written: not drift
            }
            if ($remote->equals(ProviderRecord::fromRecord($record))) {
                $record->synced((string) $remote->id);
                ++$matched;
            } else {
                $record->setDrift('changed');
                $record->linkProviderId((string) $remote->id);
            }
            $zone->manageProviderId((string) $remote->id);
        }
        foreach ($compared['onlyLocal'] as $record) {
            if (in_array($record->getState(), ['pending', 'failed'], true) || $record->isSystem()) {
                continue;
            }
            $record->setDrift('missing');
        }
        $imported = 0;
        foreach ($compared['onlyRemote'] as $remote) {
            $record = new DnsRecord($zone, $remote->name, $remote->type, $remote->value, $remote->ttl === 1 ? 300 : $remote->ttl, $remote->priority, $remote->weight, $remote->port, $remote->proxied, $remote->comment, 'external');
            $record->synced((string) $remote->id);
            $this->em->persist($record);
            $zone->manageProviderId((string) $remote->id);
            ++$imported;
        }
        $this->em->flush(); // the count below reads the database

        $zone->setSync($this->driftCount($zone) > 0 ? 'drift' : 'in_sync', []);
        $zone->setLastSyncError(null);
        $zone->reconciled();
        $this->em->flush();

        return ['imported' => $imported, 'drift' => $this->driftCount($zone), 'matched' => $matched, 'unsupported' => $compared['unsupported']];
    }

    /**
     * What differs, read live, nothing changed.
     *
     * @return array{onlyAtProvider: list<array<string, mixed>>, onlyLocal: list<array<string, mixed>>, different: list<array<string, mixed>>, unsupported: int}
     */
    public function diff(DnsZone $zone): array
    {
        $compared = $this->compare($zone, $this->sync->token($zone->getProvider()));
        $item = static fn (?DnsRecord $local, ?ProviderRecord $remote): array => [
            'recordId' => $local?->getId(), 'name' => $local?->getName() ?? $remote?->name, 'type' => $local?->getType() ?? $remote?->type,
            'local' => $local === null ? null : self::show($local->getType(), $local->getValue(), $local->getPriority()),
            'provider' => $remote === null ? null : self::show($remote->type, $remote->value, $remote->priority),
        ];
        $different = [];
        foreach ($compared['pairs'] as [$record, $remote]) {
            in_array($record->getState(), ['pending', 'failed'], true) || $remote->equals(ProviderRecord::fromRecord($record)) || $different[] = $item($record, $remote);
        }

        return [
            'onlyAtProvider' => array_map(static fn (ProviderRecord $r) => $item(null, $r), $compared['onlyRemote']),
            'onlyLocal' => array_values(array_map(static fn (DnsRecord $r) => $item($r, null), array_filter($compared['onlyLocal'], static fn (DnsRecord $r) => !$r->isSystem() && !in_array($r->getState(), ['pending', 'failed'], true)))),
            'different' => $different,
            'unsupported' => $compared['unsupported'],
        ];
    }

    /** Resolves drift of one record by taking over the provider's state (`missing`: the record is dropped here too) */
    public function adopt(DnsZone $zone, DnsRecord $record): void
    {
        $provider = $zone->getProvider();
        $remote = null;
        foreach ($this->external->listRecords($provider->getType(), $this->sync->token($provider), $this->sync->zoneId($zone), $unsupported, $record->getName(), $record->getType()) as $r) {
            if ($r->id === $record->getProviderRecordId()) {
                $remote = $r;
            }
        }
        if ($remote === null) {
            $zone->releaseProviderId((string) $record->getProviderRecordId());
            $this->em->remove($record);
        } else {
            $record->takeOver($remote->value, $remote->ttl === 1 ? 300 : $remote->ttl, $remote->priority, $remote->weight, $remote->port, $remote->proxied, $remote->comment, (string) $remote->id);
        }
        $this->em->flush();
        $zone->setSync($this->records->driftCount($zone) > 0 ? 'drift' : 'in_sync', []);
        $this->em->flush();
    }

    public function driftCount(DnsZone $zone): int
    {
        return $this->records->driftCount($zone);
    }

    /**
     * @return array{pairs: list<array{DnsRecord, ProviderRecord}>, onlyLocal: list<DnsRecord>, onlyRemote: list<ProviderRecord>, unsupported: int}
     */
    private function compare(DnsZone $zone, string $token): array
    {
        $provider = $zone->getProvider();
        $zoneId = $this->sync->zoneId($zone);
        $remote = $this->external->listRecords($provider->getType(), $token, $zoneId, $unsupported);
        $byId = [];
        foreach ($remote as $r) {
            $byId[$r->id] = $r;
        }
        $claimed = [];
        $pairs = $onlyLocal = [];
        $locals = $this->em->getRepository(DnsRecord::class)->findBy(['zone' => $zone], ['name' => 'ASC', 'type' => 'ASC', 'id' => 'ASC']);
        foreach ($locals as $record) {
            $match = $record->getProviderRecordId() !== null && isset($byId[$record->getProviderRecordId()]) ? $byId[$record->getProviderRecordId()] : null;
            if ($match === null) {
                $want = ProviderRecord::fromRecord($record);
                foreach ($remote as $r) {
                    if (!isset($claimed[$r->id]) && $r->sameData($want) && !$this->takenById($locals, $r->id)) {
                        $match = $r;
                        break;
                    }
                }
            }
            if ($match === null) {
                $onlyLocal[] = $record;
                continue;
            }
            $claimed[$match->id] = true;
            $pairs[] = [$record, $match];
        }
        $onlyRemote = array_values(array_filter($remote, static fn (ProviderRecord $r) => !isset($claimed[$r->id])));

        return ['pairs' => $pairs, 'onlyLocal' => $onlyLocal, 'onlyRemote' => $onlyRemote, 'unsupported' => $unsupported ?? 0];
    }

    /** @param list<DnsRecord> $locals */
    private function takenById(array $locals, ?string $id): bool
    {
        foreach ($locals as $l) {
            if ($l->getProviderRecordId() === $id && $id !== null) {
                return true;
            }
        }

        return false;
    }

    private static function show(string $type, string $value, ?int $priority): string
    {
        $text = ($priority === null ? '' : $priority.' ').$value;

        return mb_strlen($text) > 120 ? mb_substr($text, 0, 117).'…' : $text;
    }
}
