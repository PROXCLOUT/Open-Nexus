<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Domain\DnsTarget;
use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** The records of a zone as desired state: reading, adding (also for other modules: mail, certificates, ingress) and writing RRsets to the backend. */
final readonly class ZoneRecords
{
    public function __construct(private EntityManagerInterface $em, private DnsBackend $backend, private DnsTarget $target, private Settings $settings, private ProviderSync $sync)
    {
    }

    /** @return list<DnsRecord> */
    public function all(DnsZone $zone): array
    {
        return $this->em->getRepository(DnsRecord::class)->findBy(['zone' => $zone], ['name' => 'ASC', 'type' => 'ASC', 'id' => 'ASC']);
    }

    public function count(DnsZone $zone): int
    {
        return $this->em->getRepository(DnsRecord::class)->count(['zone' => $zone]);
    }

    public function driftCount(DnsZone $zone): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(r.id) FROM '.DnsRecord::class.' r WHERE r.zone = :z AND r.drift IS NOT NULL')->setParameter('z', $zone)->getSingleScalarResult();
    }

    public function defaultTtl(DnsZone $zone): int
    {
        return $zone->getProvider()->getDefaultTtl() ?? 3600;
    }

    /** @return DnsRecord|null the identical record, if any */
    public function find(DnsZone $zone, string $name, string $type, string $value, ?int $priority = null, ?int $weight = null, ?int $port = null): ?DnsRecord
    {
        foreach ($this->em->getRepository(DnsRecord::class)->findBy(['zone' => $zone, 'name' => $name, 'type' => $type]) as $r) {
            if ($r->getValue() === $value && $r->getPriority() === $priority && $r->getWeight() === $weight && $r->getPort() === $port) {
                return $r;
            }
        }

        return null;
    }

    /**
     * Adds a record to the desired state (no write to the backend, see `push`). An identical record is returned unchanged.
     *
     * @param array{priority?: int|null, weight?: int|null, port?: int|null, proxied?: bool|null, comment?: string|null} $extra
     */
    public function add(DnsZone $zone, string $name, string $type, string $value, ?int $ttl = null, array $extra = [], string $managedBy = 'user'): DnsRecord
    {
        $existing = $this->find($zone, $name, $type, $value, $extra['priority'] ?? null, $extra['weight'] ?? null, $extra['port'] ?? null);
        if ($existing !== null) {
            return $existing;
        }
        $record = new DnsRecord($zone, $name, $type, $value, $ttl ?? $this->defaultTtl($zone), $extra['priority'] ?? null, $extra['weight'] ?? null, $extra['port'] ?? null, $extra['proxied'] ?? null, $extra['comment'] ?? null, $managedBy);
        $this->em->persist($record);

        return $record;
    }

    /** The NS records at the apex that belong to the zone itself */
    public function addSystemRecords(DnsZone $zone): void
    {
        foreach ($zone->getNameservers() as $ns) {
            $this->add($zone, $zone->getDomain(), 'NS', $ns, 3600, [], 'system')->mark('applied');
        }
    }

    /**
     * What the template adds: `settings.dns.templateRecords` ([{name, type, value, ttl?}], `@` = apex) or the default: the platform address.
     *
     * @return list<array{name: string, type: string, value: string, ttl: int|null}>
     */
    public function template(DnsZone $zone): array
    {
        $domain = $zone->getDomain();
        $custom = $this->settings->getJson('dns.templateRecords');
        if (is_array($custom) && $custom !== []) {
            $out = [];
            foreach ($custom as $r) {
                if (is_array($r) && is_string($r['name'] ?? null) && in_array($r['type'] ?? null, RecordData::TYPES, true) && is_string($r['value'] ?? null)) {
                    $out[] = ['name' => RecordData::name($domain, $r['name']), 'type' => $r['type'], 'value' => $r['value'], 'ttl' => is_int($r['ttl'] ?? null) ? $r['ttl'] : null];
                }
            }

            return $out;
        }
        $target = $this->target->describe();

        return match ($target['type']) {
            'CNAME' => [['name' => 'www.'.$domain, 'type' => 'CNAME', 'value' => $target['value'], 'ttl' => null]],
            default => [['name' => $domain, 'type' => $target['type'], 'value' => $target['value'], 'ttl' => null], ['name' => 'www.'.$domain, 'type' => 'CNAME', 'value' => $domain, 'ttl' => null]],
        };
    }

    /**
     * Writes the current state of the RRsets `name`+`type` to the backend and marks their records applied (or deleted RRsets away).
     *
     * @param list<array{string, string}> $keys [name, type] pairs
     */
    public function push(DnsZone $zone, array $keys, ?string $requestId = null, ?string $jobId = null): void
    {
        $set = $delete = [];
        $all = [];
        foreach ($this->all($zone) as $r) {
            $all[$r->getName().'|'.$r->getType()][] = $r;
        }
        if ($this->sync->handles($zone->getProvider())) {
            // provider with record ids (Cloudflare): record by record, foreign records untouched (ADR-0025)
            $this->sync->guard($zone, function () use ($zone, $keys, $all): void {
                foreach ($keys as [$name, $type]) {
                    $this->sync->pushRrset($zone, $name, $type, $all[$name.'|'.$type] ?? []);
                }
            });
            foreach ($keys as [$name, $type]) {
                foreach ($all[$name.'|'.$type] ?? [] as $r) {
                    $r->mark($r->getState(), $jobId);
                }
            }
            $this->em->flush();
            $zone->setSync($this->driftCount($zone) > 0 ? 'drift' : 'in_sync', []); // writing may have cleared (or found) drift
            $this->em->flush();

            return;
        }
        foreach ($keys as [$name, $type]) {
            $records = $all[$name.'|'.$type] ?? [];
            if ($records === []) {
                $delete[] = ['name' => $name, 'type' => $type];
            } else {
                $set[] = ['name' => $name, 'type' => $type, 'ttl' => min(array_map(static fn (DnsRecord $r) => $r->getTtl(), $records)), 'records' => array_map(RecordData::data(...), $records), 'proxied' => $this->proxied($records)];
            }
        }
        $serial = null;
        $set === [] || $serial = $this->backend->setRecords($zone, $set, $requestId === null ? null : $requestId.':s');
        $delete === [] || $serial = $this->backend->deleteRecords($zone, $delete, $requestId === null ? null : $requestId.':d') ?? $serial;
        foreach ($keys as [$name, $type]) {
            foreach ($all[$name.'|'.$type] ?? [] as $r) {
                $r->mark('applied', $jobId);
            }
        }
        $serial === null || $zone->setSerial($serial);
        $this->em->flush();
    }

    /** @param list<DnsRecord> $records */
    private function proxied(array $records): ?bool
    {
        $explicit = false;
        foreach ($records as $r) {
            $proxied = $r->toArray()['proxied'];
            if ($proxied === true) {
                return true;
            }
            $explicit = $explicit || $proxied === false; // e.g. the mail host: DNS only on purpose
        }

        return $explicit ? false : null;
    }
}
