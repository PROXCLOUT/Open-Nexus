<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Entity\Domain;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** Housekeeping of the WAF: retention of hits (`eventRetentionDays`) and the warning about attack spikes (`spikeAlert`, at most one per hour and website). */
final readonly class WafMaintenance
{
    public function __construct(private EntityManagerInterface $em, private WafSettings $settings, private Events $events)
    {
    }

    /** @return int deleted hits */
    public function prune(?\DateTimeImmutable $now = null): int
    {
        $limit = ($now ?? new \DateTimeImmutable())->getTimestamp() - $this->settings->int('eventRetentionDays') * 86400;

        return (int) $this->em->getConnection()->executeStatement('DELETE FROM waf_events WHERE ts < ?', [$limit]);
    }

    /** @return int announced spikes */
    public function spikes(?\DateTimeImmutable $now = null): int
    {
        if (!$this->settings->bool('spikeAlert.enabled')) {
            return 0;
        }
        $now ??= new \DateTimeImmutable();
        $t = $now->getTimestamp();
        $factor = (float) $this->settings->section()->raw('spikeAlert.factor');
        $min = $this->settings->int('spikeAlert.minBlockedPerHour');
        $count = 0;
        $recent = $this->counts($t - 3600, $t);
        $before = $this->counts($t - 25 * 3600, $t - 3600);
        foreach ($recent as $domainId => $blocked) {
            $baseline = ($before[$domainId] ?? 0) / 24;
            if ($blocked < $min || $blocked < $factor * max($baseline, 1.0)) {
                continue;
            }
            $domain = $this->em->find(Domain::class, $domainId);
            $domain === null || $this->events->publish(
                'waf.attack_spike',
                ['domain' => $domain->getHostname(), 'blocked' => $blocked, 'baseline' => (int) round($baseline), 'windowMinutes' => 60],
                ['customerId' => $domain->customerId(), 'subscriptionId' => (string) $domain->subscriptionId(), 'domainId' => $domainId],
                'waf.spike.'.$domainId.'.'.intdiv($t, 3600),
            ) === null || ++$count;
        }

        return $count;
    }

    /** @return array<string, int> blocked hits per domain in [from, to) */
    private function counts(int $from, int $to): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative("SELECT domain_id, COUNT(*) AS n FROM waf_events WHERE action = 'blocked' AND ts >= ? AND ts < ? GROUP BY domain_id", [$from, $to]);

        return array_map('intval', array_column($rows, 'n', 'domain_id'));
    }
}
