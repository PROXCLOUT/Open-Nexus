<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\Monitor;
use App\Entity\MonitorLocation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The scheduled run of `nexus:monitors:run` (development and single-server installs: the control plane is the `builtin` location):
 * ensures the managed monitors, probes every monitor of the builtin location that is due, stores the results, prunes by
 * `monitoring.resultRetentionDays` and reports agent locations that have gone silent.
 */
final readonly class MonitorRunner
{
    public function __construct(
        private EntityManagerInterface $em,
        private Probe $probe,
        private Results $results,
        private Monitors $monitors,
        private Locations $locations,
        private MonitoringSettings $settings,
    ) {
    }

    /** @return array{managed: int, checked: int, pruned: int, silent: int} */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $managed = $this->monitors->ensureManaged();
        $checked = 0;
        if ($this->locations->builtin()->isEnabled()) {
            /** @var Monitor $monitor */
            foreach ($this->em->getRepository(Monitor::class)->findBy(['paused' => false]) as $monitor) {
                if (in_array(MonitorLocation::BUILTIN_ID, $monitor->getLocations(), true) && $this->due($monitor, $now)) {
                    $this->check($monitor, $now, false);
                    ++$checked;
                }
            }
        }
        $silent = $this->locations->detectSilence(new \DateTimeImmutable('@'.$now));

        return ['managed' => $managed, 'checked' => $checked, 'pruned' => $this->prune($now), 'silent' => $silent];
    }

    /** One check at the builtin location right now; a manual check is stored but never opens an incident */
    public function check(Monitor $monitor, int $now, bool $manual): ProbeResult
    {
        $result = $this->probe->run($monitor->getType(), $monitor->getSpec(), $monitor->isPlatform());
        $manual || $monitor->recordProbe(new \DateTimeImmutable('@'.$now));
        $this->results->record($monitor, MonitorLocation::BUILTIN_ID, $now, $result, $manual);
        $this->em->flush();

        return $result;
    }

    /** Deletes results older than the retention. @return int deleted rows */
    public function prune(?int $now = null): int
    {
        $limit = ($now ?? time()) - $this->settings->int('resultRetentionDays') * 86400;

        return (int) $this->em->getConnection()->executeStatement('DELETE FROM monitor_results WHERE ts < ?', [$limit]);
    }

    private function due(Monitor $monitor, int $now): bool
    {
        $last = $monitor->getLastProbeAt();

        return $last === null || $now - $last->getTimestamp() >= $monitor->getIntervalSeconds();
    }
}
