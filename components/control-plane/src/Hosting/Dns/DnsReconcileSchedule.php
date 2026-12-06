<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsZone;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;

/** The periodic part of the abgleich (ADR-0025 §2): active zones at a provider with an API are reconciled at most every {@see self::EVERY_HOURS} hours (called from `nexus:reconcile`). */
final readonly class DnsReconcileSchedule
{
    public const EVERY_HOURS = 6;

    public function __construct(private EntityManagerInterface $em, private ProviderSync $sync, private JobQueue $jobs, private \App\Module\Modules $modules)
    {
    }

    /** @return int number of jobs queued */
    public function run(\DateTimeImmutable $now = new \DateTimeImmutable()): int
    {
        if (!$this->modules->enabled(\App\Module\Modules::DNS)) {
            return 0; // the own name server is switched off: no reconcile jobs
        }
        $due = $now->modify('-'.self::EVERY_HOURS.' hours');
        $queued = 0;
        foreach ($this->em->getRepository(DnsZone::class)->findBy(['status' => 'active']) as $zone) {
            if (!$this->sync->handles($zone->getProvider()) || ($zone->getLastReconciledAt() !== null && $zone->getLastReconciledAt() > $due)) {
                continue;
            }
            $this->jobs->enqueue('dns.reconcile', JobQueue::SYSTEM, $zone->getDomain(), ['zoneId' => $zone->getId()], $zone, ['type' => 'dnszone', 'id' => $zone->getId()]);
            ++$queued;
        }

        return $queued;
    }
}
