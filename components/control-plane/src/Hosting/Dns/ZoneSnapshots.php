<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\DnsZoneSnapshot;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Snapshots of the records of a zone before critical changes, and restoring them (ADR-0025 §4: "undo where possible").
 *
 * Restoring touches only what a person may change: records of the platform's own modules (mail, verification, certificate, ingress, system)
 * and locked records stay as they are, in the zone and in the snapshot.
 */
final readonly class ZoneSnapshots
{
    private const PROTECTED = ['mail', 'verification', 'certificate', 'ingress', 'system'];

    public function __construct(private EntityManagerInterface $em, private ZoneRecords $records)
    {
    }

    public function take(DnsZone $zone, string $reason, string $actor = 'system'): DnsZoneSnapshot
    {
        $snapshot = new DnsZoneSnapshot($zone, $reason, array_map(static fn (DnsRecord $r) => $r->snapshot(), $this->records->all($zone)), $actor);
        $this->em->persist($snapshot);
        $this->em->flush();
        $all = $this->em->getRepository(DnsZoneSnapshot::class)->findBy(['zone' => $zone], ['createdAt' => 'DESC', 'id' => 'DESC']);
        foreach (array_slice($all, DnsZoneSnapshot::KEEP) as $old) {
            $this->em->remove($old);
        }
        $this->em->flush();

        return $snapshot;
    }

    /**
     * What a restore would do.
     *
     * @return array{add: list<array<string, mixed>>, update: list<array{record: DnsRecord, changes: array<string, mixed>}>, remove: list<DnsRecord>}
     */
    public function preview(DnsZone $zone, DnsZoneSnapshot $snapshot): array
    {
        $wanted = [];
        foreach ($snapshot->getRecords() as $s) {
            in_array($s['managedBy'], self::PROTECTED, true) || $wanted[self::key($s)] = $s;
        }
        $add = $update = $remove = [];
        $seen = [];
        foreach ($this->records->all($zone) as $r) {
            if (in_array($r->getManagedBy(), self::PROTECTED, true) || $r->isLocked()) {
                continue;
            }
            $key = self::key($r->snapshot());
            if (!isset($wanted[$key])) {
                $remove[] = $r;
                continue;
            }
            $seen[$key] = true;
            $w = $wanted[$key];
            $changes = [];
            foreach (['ttl', 'proxied', 'comment'] as $field) {
                $w[$field] === $r->snapshot()[$field] || $changes[$field] = $w[$field];
            }
            $changes === [] || $update[] = ['record' => $r, 'changes' => $changes];
        }
        foreach ($wanted as $key => $s) {
            isset($seen[$key]) || $this->conflicting($zone, $s) || $add[] = $s;
        }

        return ['add' => $add, 'update' => $update, 'remove' => $remove];
    }

    /** @return array{added: int, updated: int, removed: int} */
    public function restore(DnsZone $zone, DnsZoneSnapshot $snapshot, string $actor): array
    {
        $plan = $this->preview($zone, $snapshot);
        $this->take($zone, 'restore', $actor); // undo of the undo
        $keys = [];
        foreach ($plan['remove'] as $r) {
            $keys[] = [$r->getName(), $r->getType()];
            $this->em->remove($r);
        }
        foreach ($plan['update'] as ['record' => $r, 'changes' => $changes]) {
            $keys[] = [$r->getName(), $r->getType()];
            $r->change($changes);
        }
        foreach ($plan['add'] as $s) {
            $keys[] = [$s['name'], $s['type']];
            $record = new DnsRecord($zone, $s['name'], $s['type'], $s['value'], (int) $s['ttl'], $s['priority'], $s['weight'], $s['port'], $s['proxied'], $s['comment'], $s['managedBy']);
            $record->lock((bool) $s['isLocked']);
            $record->setSyncEnabled((bool) $s['syncEnabled']);
            $s['templateId'] === null || $record->fromTemplate((string) $s['templateId'], (int) $s['templateVersion']);
            $this->em->persist($record);
        }
        $this->em->flush();
        $this->records->push($zone, array_values(array_unique($keys, SORT_REGULAR)));

        return ['added' => count($plan['add']), 'updated' => count($plan['update']), 'removed' => count($plan['remove'])];
    }

    /** A record of the snapshot cannot come back while a record of the zone blocks its name (CNAME next to others) */
    private function conflicting(DnsZone $zone, array $s): bool
    {
        foreach ($this->records->all($zone) as $r) {
            if ($r->getName() !== $s['name']) {
                continue;
            }
            if (($s['type'] === 'CNAME' || $r->getType() === 'CNAME') && $r->getType() !== $s['type'] && (in_array($r->getManagedBy(), self::PROTECTED, true) || $r->isLocked())) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $s */
    private static function key(array $s): string
    {
        return implode('|', [$s['name'], $s['type'], ProviderRecord::normalize($s['type'], (string) $s['value']), $s['priority'] ?? '', $s['weight'] ?? '', $s['port'] ?? '']);
    }
}
