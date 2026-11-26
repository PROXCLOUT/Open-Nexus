<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Domain\DomainZones;
use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\Job;
use App\Event\Events;
use App\Hosting\Dns\Template\DnsTemplates;
use App\Hosting\Dns\Template\TemplateSync;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** The work behind zone jobs: provisioning, DNSSEC, template, import, abgleich with the backend, removal. */
final readonly class DnsZones
{
    public function __construct(private EntityManagerInterface $em, private DnsBackend $backend, private ZoneRecords $records, private Events $events, private DomainZones $domainZones, private ProviderSync $sync, private ZoneReconciler $reconciler, private ZoneSnapshots $snapshots, private TemplateSync $templateSync, private DnsTemplates $templates)
    {
    }

    /**
     * @return array{nameservers: list<string>} what the customer sets at the registrar (`Job.result`)
     */
    public function provision(DnsZone $zone, bool $applyTemplate, bool $dnssec, Job $job): array
    {
        $result = $this->backend->setZone($zone, $dnssec, $job->step('zone.set'));
        $zone->setSerial($result['serial'] ?? $zone->getSerial());
        $this->applyDnssec($zone, $dnssec, $result['dnssec']);
        if ($this->sync->handles($zone->getProvider())) {
            // the zone must exist at the provider (found by name, created in the account if known); records already there are taken over first
            $this->sync->guard($zone, fn () => $this->reconciler->reconcile($zone)); // finds or creates the zone first
        } else {
            $this->records->addSystemRecords($zone);
        }
        $applyTemplate && $this->provisionTemplate($zone, $job);
        $this->em->flush();
        $this->records->push($zone, $this->keys($this->records->all($zone)), $job->step('records'), $job->getId());
        $zone->setStatus('active');
        $this->domainZones->linkZone($zone);
        $this->em->flush();
        $this->refreshStatus($zone);
        $this->events->publish('dns.zone_created', ['domain' => $zone->getDomain()], $this->ids($zone), 'dns.zone_created:'.$zone->getId());

        return ['nameservers' => $zone->getNameservers()];
    }

    public function updateDnssec(DnsZone $zone, bool $enabled, Job $job): void
    {
        $result = $this->backend->setZone($zone, $enabled, $job->step('zone.dnssec'));
        $this->applyDnssec($zone, $enabled, $result['dnssec']);
        $this->em->flush();
    }

    /**
     * Zone from the account of the provider (`importDnsProviderZone`): all records there become `external`, nothing is written.
     *
     * @return array{nameservers: list<string>, imported: int}
     */
    public function importFromProvider(DnsZone $zone, Job $job): array
    {
        $result = $this->sync->guard($zone, fn () => $this->reconciler->reconcile($zone));
        $zone->setStatus('active');
        $this->domainZones->linkZone($zone);
        $this->em->flush();
        $this->events->publish('dns.zone_created', ['domain' => $zone->getDomain()], $this->ids($zone), 'dns.zone_created:'.$zone->getId());

        return ['nameservers' => $zone->getNameservers(), 'imported' => $result['imported']];
    }

    /** The job `dns.reconcile` @return array{imported: int, drift: int, matched: int, unsupported: int} */
    public function reconcile(DnsZone $zone): array
    {
        return $this->sync->guard($zone, fn () => $this->reconciler->reconcile($zone));
    }

    /** @return array{added: int, updated: int, removed: int} */
    public function restore(DnsZone $zone, \App\Entity\DnsZoneSnapshot $snapshot, Job $job): array
    {
        return $this->sync->guard($zone, fn () => $this->snapshots->restore($zone, $snapshot, $job->getActor()));
    }

    /** Pushes the whole zone again and reads the state back (`syncDnsZone`, idempotent) */
    public function sync(DnsZone $zone, Job $job): void
    {
        if ($this->sync->handles($zone->getProvider())) {
            // provider with record ids: read the real state, then write only what was changed here and is still waiting
            $this->reconcile($zone);
            $this->records->push($zone, $this->keys(array_filter($this->records->all($zone), static fn (DnsRecord $r) => in_array($r->getState(), ['pending', 'failed'], true))), $job->step('records'), $job->getId());
            $this->reconcile($zone);

            return;
        }
        $result = $this->backend->setZone($zone, $zone->getDnssec()['enabled'], $job->step('zone.set'));
        $zone->setSerial($result['serial'] ?? $zone->getSerial());
        $this->records->push($zone, $this->keys($this->records->all($zone)), $job->step('records'), $job->getId());
        $this->refreshStatus($zone);
        $this->em->flush();
    }

    public function remove(DnsZone $zone, Job $job): void
    {
        $zone->setStatus('deleting');
        $this->em->flush();
        $this->backend->deleteZone($zone, $job->step('zone.delete'));
        $this->domainZones->unlinkZone($zone);
        $this->em->flush();
        $domain = $zone->getDomain();
        $ids = $this->ids($zone);
        foreach ($this->records->all($zone) as $record) {
            $this->em->remove($record);
        }
        $this->em->remove($zone);
        $this->em->flush();
        $this->events->publish('dns.zone_deleted', ['domain' => $domain], $ids);
    }

    /**
     * `applyDnsTemplate`: the assigned templates with the conflict rules (ADR-0025), or without assignments the former default (settings, platform target).
     *
     * @return array{added: int, created: int, updated: int, deleted: int, skipped: int}
     */
    public function applyTemplate(DnsZone $zone, Job $job, bool $removeObsolete = false): array
    {
        if ($this->templates->assignments($zone) !== []) {
            $result = $this->templated(fn () => $this->templateSync->apply($zone, $removeObsolete, $job->getActor()));

            return ['added' => $result['created']] + $result;
        }
        $added = $this->addTemplate($zone);
        $this->em->flush();
        $this->records->push($zone, $this->keys($added), $job->step('template'), $job->getId());

        return ['added' => count($added), 'created' => count($added), 'updated' => 0, 'deleted' => 0, 'skipped' => 0];
    }

    /** New zone: the default template (assigned to the apex and applied), else the former default */
    private function provisionTemplate(DnsZone $zone, Job $job): void
    {
        $default = $this->templates->defaultFor($zone);
        if ($default === null) {
            $this->addTemplate($zone);

            return;
        }
        $this->em->persist(new \App\Entity\DnsTemplateAssignment($zone, $default, $zone->getDomain()));
        $this->em->flush();
        $this->templated(fn () => $this->templateSync->apply($zone, false, $job->getActor()));
    }

    /** @template T @param \Closure(): T $call @return T */
    private function templated(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (\App\Api\ProblemException $e) {
            throw new JobFailure($e->errorCode, $e->params);
        }
    }

    /**
     * Import: `merge` adds what is missing, `replace` also removes every non-protected record that is not in the file.
     *
     * @param list<array<string, mixed>> $parsed
     *
     * @return array{added: int, removed: int}
     */
    public function import(DnsZone $zone, array $parsed, string $mode, Job $job): array
    {
        $keys = [];
        $added = $removed = 0;
        $keep = [];
        $mode === 'replace' && $this->snapshots->take($zone, 'import_replace', $job->getActor());
        foreach ($parsed as $p) {
            $existing = $this->records->find($zone, $p['name'], $p['type'], $p['value'], $p['priority'] ?? null, $p['weight'] ?? null, $p['port'] ?? null);
            if ($existing !== null) {
                $keep[$existing->getId()] = true;
                continue;
            }
            if ($this->conflicts($zone, $p['name'], $p['type'])) {
                continue;
            }
            $record = $this->records->add($zone, $p['name'], $p['type'], $p['value'], $p['ttl'] ?? null, ['priority' => $p['priority'] ?? null, 'weight' => $p['weight'] ?? null, 'port' => $p['port'] ?? null]);
            $this->em->flush();
            $keep[$record->getId()] = true;
            $keys[] = $record;
            ++$added;
        }
        $gone = [];
        if ($mode === 'replace') {
            foreach ($this->records->all($zone) as $r) {
                if (!$r->isProtected() && !isset($keep[$r->getId()]) && $r->getState() !== 'pending') {
                    $gone[] = $r;
                    $this->em->remove($r);
                    ++$removed;
                }
            }
        }
        $this->em->flush();
        $this->records->push($zone, $this->keys([...$keys, ...$gone]), $job->step('import'), $job->getId());

        return ['added' => $added, 'removed' => $removed];
    }

    /** What an import would do (for the plan): [to add, to remove] */
    public function importPreview(DnsZone $zone, array $parsed, string $mode): array
    {
        $add = $keep = [];
        foreach ($parsed as $p) {
            $existing = $this->records->find($zone, $p['name'], $p['type'], $p['value'], $p['priority'] ?? null, $p['weight'] ?? null, $p['port'] ?? null);
            $existing === null ? ($this->conflicts($zone, $p['name'], $p['type']) || $add[] = $p) : $keep[$existing->getId()] = true;
        }
        $remove = [];
        if ($mode === 'replace') {
            foreach ($this->records->all($zone) as $r) {
                $r->isProtected() || isset($keep[$r->getId()]) || $remove[] = $r;
            }
        }

        return [$add, $remove];
    }

    /** @return list<array<string, mixed>> the nodes; also stored on the zone */
    public function refreshStatus(DnsZone $zone): array
    {
        $nodes = $this->backend->status($zone);
        $status = match (true) {
            $this->sync->handles($zone->getProvider()) => $this->records->driftCount($zone) > 0 ? 'drift' : 'in_sync',
            !$zone->getProvider()->isPowerDns() => 'not_applicable',
            array_filter($nodes, static fn (array $n) => $n['status'] === 'failed') !== [] => 'failed',
            array_filter($nodes, static fn (array $n) => $n['status'] === 'lagging') !== [] => 'lagging',
            default => 'in_sync',
        };
        $zone->setSync($status, $nodes);
        $primary = $nodes[0]['serial'] ?? null;
        $primary === null || $zone->setSerial($primary);

        return $nodes;
    }

    /** CNAME next to other records of the name, or a record next to a CNAME */
    public function conflicts(DnsZone $zone, string $name, string $type): bool
    {
        $same = array_filter($this->records->all($zone), static fn (DnsRecord $r) => $r->getName() === $name);
        if ($name === $zone->getDomain() && $zone->getProvider()->getType() === 'cloudflare') {
            // Cloudflare flattens a CNAME at the apex: it may stand next to MX, TXT, CAA, but never next to an address record
            $address = static fn (string $t): bool => in_array($t, ['A', 'AAAA', 'CNAME'], true);

            return $address($type) && array_filter($same, static fn (DnsRecord $r) => $address($r->getType()) && ($type === 'CNAME' || $r->getType() === 'CNAME')) !== [];
        }
        if ($type === 'CNAME') {
            return $name === $zone->getDomain() || $same !== [];
        }

        return array_filter($same, static fn (DnsRecord $r) => $r->getType() === 'CNAME') !== [];
    }

    /** @return list<DnsRecord> the records added */
    private function addTemplate(DnsZone $zone): array
    {
        $added = [];
        foreach ($this->records->template($zone) as $t) {
            if ($this->records->find($zone, $t['name'], $t['type'], $t['value']) !== null || $this->conflicts($zone, $t['name'], $t['type'])) {
                continue;
            }
            $this->em->flush(); // `conflicts()` reads the database
            $added[] = $this->records->add($zone, $t['name'], $t['type'], $t['value'], $t['ttl'], [], 'template');
        }

        return $added;
    }

    /**
     * @param list<DnsRecord> $records
     *
     * @return list<array{string, string}> the distinct [name, type] of the records
     */
    private function keys(array $records): array
    {
        $keys = [];
        foreach ($records as $r) {
            $keys[$r->getName().'|'.$r->getType()] = [$r->getName(), $r->getType()];
        }

        return array_values($keys);
    }

    /** @param array<string, mixed>|null $result `dnssec` of dns.zone.set */
    private function applyDnssec(DnsZone $zone, bool $enabled, ?array $result): void
    {
        if (!$enabled) {
            $zone->setDnssec(false, 'off', []);

            return;
        }
        $ds = array_map(static fn (array $d) => ['keyTag' => (int) $d['keyTag'], 'algorithm' => (int) $d['algorithm'], 'digestType' => (int) $d['digestType'], 'digest' => (string) $d['digest']], $result['dsRecords'] ?? []);
        $zone->setDnssec(true, ($result['status'] ?? 'active') === 'active' ? 'pending_ds' : 'error', $ds);
    }

    /** @return array<string, string> */
    public function ids(DnsZone $zone): array
    {
        return ['customerId' => $zone->customerId(), 'subscriptionId' => (string) $zone->subscriptionId()];
    }
}
