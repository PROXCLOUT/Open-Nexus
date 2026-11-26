<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsProvider;
use App\Entity\DnsRecord;
use App\Entity\DnsZone;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DnsJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private DnsZones $zones, private ZoneRecords $records, private ZoneReconciler $reconciler, private ProviderSync $sync)
    {
    }

    public static function types(): array
    {
        return ['dns.zone_create', 'dns.zone_update', 'dns.zone_delete', 'dns.record_change', 'dns.template_apply', 'dns.import_apply', 'dns.sync', 'dns.provider_delete', 'dns.zone_import', 'dns.reconcile', 'dns.snapshot_restore', 'dns.record_adopt'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();
        if ($job->getType() === 'dns.provider_delete') {
            $provider = $this->em->find(DnsProvider::class, $p['providerId']);
            if ($provider !== null) {
                $this->em->getRepository(DnsZone::class)->count(['provider' => $provider]) === 0 || throw new JobFailure('dns.provider_in_use');
                $this->em->remove($provider);
                $this->em->flush();
            }

            return null;
        }
        $zone = $this->em->find(DnsZone::class, $p['zoneId']);
        if ($zone === null) {
            if ($job->getType() === 'dns.zone_delete') {
                return null; // already gone
            }
            throw new JobFailure('dnszone.not_found');
        }

        return match ($job->getType()) {
            'dns.zone_create' => $this->zones->provision($zone, $p['applyTemplate'], $p['dnssec'], $job),
            'dns.zone_update' => $this->update($zone, $p, $job),
            'dns.zone_delete' => $this->none($this->zones->remove($zone, $job)),
            'dns.record_change' => $this->none($this->recordChange($zone, $p, $job)),
            'dns.template_apply' => $this->zones->applyTemplate($zone, $job, (bool) ($p['removeObsolete'] ?? false)),
            'dns.zone_import' => $this->zones->importFromProvider($zone, $job),
            'dns.reconcile' => $this->zones->reconcile($zone),
            'dns.snapshot_restore' => $this->restore($zone, $p, $job),
            'dns.record_adopt' => $this->none($this->adopt($zone, $p)),
            'dns.import_apply' => $this->zones->import($zone, BindFile::parse($zone->getDomain(), $p['text']), $p['mode'], $job),
            default => $this->none($this->zones->sync($zone, $job)),
        };
    }

    public function failed(Job $job): void
    {
        $p = $job->getPayload();
        $zone = isset($p['zoneId']) ? $this->em->find(DnsZone::class, $p['zoneId']) : null;
        if ($zone === null) {
            return;
        }
        if ($job->getType() === 'dns.record_change') {
            foreach ($this->em->getRepository(DnsRecord::class)->findBy(['zone' => $zone, 'name' => $p['name'], 'type' => $p['type']]) as $record) {
                $record->mark('failed', $job->getId());
            }
        } elseif (in_array($job->getType(), ['dns.zone_create', 'dns.zone_import'], true)) {
            $zone->setStatus('error');
        } elseif ($job->getType() === 'dns.sync') {
            $zone->setSync('failed', []);
        }
        $this->em->flush();
    }

    /** @param array<string, mixed> $p */
    private function update(DnsZone $zone, array $p, Job $job): ?array
    {
        isset($p['dnssec']) && $this->zones->updateDnssec($zone, (bool) $p['dnssec'], $job);
        isset($p['mailManaged']) && $zone->setMailManaged((bool) $p['mailManaged']);
        $this->em->flush();

        return null;
    }

    /** One RRset (`name`+`type`) changed or a record is gone: write the RRset as it is now */
    private function recordChange(DnsZone $zone, array $p, Job $job): void
    {
        if (isset($p['deleteRecordId'])) {
            $record = $this->em->find(DnsRecord::class, $p['deleteRecordId']);
            if ($record !== null) {
                $record->getProviderRecordId() === null || $zone->manageProviderId($record->getProviderRecordId()); // the person asked for it: the provider copy may go
                $this->em->remove($record);
                $this->em->flush();
            }
        }
        $this->records->push($zone, [[$p['name'], $p['type']]], $job->step('rrset'), $job->getId());
    }

    /** @param array<string, mixed> $p @return array{added: int, updated: int, removed: int} */
    private function restore(DnsZone $zone, array $p, Job $job): array
    {
        $snapshot = $this->em->find(\App\Entity\DnsZoneSnapshot::class, $p['snapshotId']);
        $snapshot !== null && $snapshot->getZone()->getId() === $zone->getId() || throw new JobFailure('dnssnapshot.not_found');

        return $this->zones->restore($zone, $snapshot, $job);
    }

    /** @param array<string, mixed> $p */
    private function adopt(DnsZone $zone, array $p): void
    {
        $record = $this->em->find(DnsRecord::class, $p['recordId']);
        $record !== null && $record->getZone()->getId() === $zone->getId() || throw new JobFailure('dnsrecord.not_found');
        $this->sync->guard($zone, fn () => $this->reconciler->adopt($zone, $record));
    }

    private function none(mixed $ignored): ?array
    {
        return null;
    }
}
