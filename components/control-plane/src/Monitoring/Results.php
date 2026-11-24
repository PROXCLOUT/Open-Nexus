<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\Incident;
use App\Entity\Monitor;
use App\Entity\MonitorLocation;
use App\Entity\MonitorResult;
use App\Event\Events;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Takes in check results and derives the state of a monitor from them (contracts/security-ops.md section 7):
 *
 * - a location is `down` after `failuresBeforeDown` consecutive failures; the monitor is `down` when the majority of the locations that
 *   currently report are down, `degraded` when only a minority is, `up` otherwise, `unknown` without results, `paused` while paused;
 * - going `down` opens an incident and raises `monitor.down`; coming back resolves it and raises `monitor.up` with `downSeconds`;
 * - run-now results are stored but never count (no incident from a manual check alone);
 * - `monitor.tls_expiring` at most once a day while the certificate has fewer days left than `tlsWarnDays`.
 */
final readonly class Results
{
    /** A location that has not reported for this many intervals no longer takes part in the majority */
    private const STALE_INTERVALS = 3;
    private const MIN_STALE_SECONDS = 600;

    private Connection $db;

    public function __construct(
        private EntityManagerInterface $em,
        private Events $events,
        private MonitoringSettings $settings,
        private Locations $locations,
    ) {
        $this->db = $em->getConnection();
    }

    /** Stores one result (a repeated `(monitor, location, time)` is ignored) and re-evaluates the monitor. @return bool whether it was new */
    public function record(Monitor $monitor, string $locationId, int $ts, ProbeResult $result, bool $manual = false): bool
    {
        $errorKey = $result->ok ? null : (in_array($result->errorKey, MonitorResult::ERRORS, true) ? $result->errorKey : 'other');
        try {
            $this->db->insert('monitor_results', [
                'monitor_id' => $monitor->getId(), 'location_id' => $locationId, 'ts' => $ts, 'ok' => $result->ok ? 1 : 0, 'response_ms' => $result->responseMs,
                'status_code' => $result->statusCode, 'error_key' => $errorKey, 'tls_days_left' => $result->tlsDaysLeft, 'manual' => $manual ? 1 : 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        $now = new \DateTimeImmutable('@'.max($ts, 0));
        $monitor->recordCheck($now);
        $this->em->flush();
        $this->warnTls($monitor, $result, $now);
        $manual || $this->evaluate($monitor, $now);

        return true;
    }

    /** The state from the results of the locations (see class comment). */
    public function evaluate(Monitor $monitor, \DateTimeImmutable $now): void
    {
        if ($monitor->isPaused()) {
            return;
        }
        $down = [];
        $pending = 0;
        $reporting = 0;
        $stale = max(self::MIN_STALE_SECONDS, self::STALE_INTERVALS * $monitor->getIntervalSeconds());
        foreach ($monitor->getLocations() as $locationId) {
            $latest = $this->latest($monitor->getId(), $locationId, $monitor->getFailuresBeforeDown());
            if ($latest === [] || $now->getTimestamp() - $latest[0]['ts'] > $stale) {
                continue;
            }
            ++$reporting;
            if (count($latest) >= $monitor->getFailuresBeforeDown() && array_sum(array_column($latest, 'ok')) === 0) {
                $down[] = $locationId;
            } elseif ($latest[0]['ok'] === 0) {
                ++$pending; // failed, but not often enough in a row yet
            }
        }
        if ($reporting === 0) {
            return; // nothing current to judge: the state stays
        }
        if ($down === [] && $pending > 0) {
            return; // a failure that has not repeated often enough yet: the state stays
        }
        $status = count($down) * 2 > $reporting ? 'down' : ($down !== [] ? 'degraded' : 'up');
        $monitor->setStatus($status, $now);
        $incident = $this->openIncident($monitor);
        if ($status === 'down') {
            $incident === null ? $this->open($monitor, $down, $now) : $incident->affect($down);
        } elseif ($incident !== null) {
            $this->close($monitor, $incident, $now);
        }
        $this->em->flush();
    }

    /** @return list<array{ts: int, ok: int}> the newest non-manual results of a location, newest first */
    private function latest(string $monitorId, string $locationId, int $limit): array
    {
        return array_map(static fn (array $r) => ['ts' => (int) $r['ts'], 'ok' => (int) $r['ok']], $this->db->fetchAllAssociative(
            'SELECT ts, ok FROM monitor_results WHERE monitor_id = ? AND location_id = ? AND manual = ? ORDER BY ts DESC LIMIT '.max(1, $limit),
            [$monitorId, $locationId, 0],
        ));
    }

    private function openIncident(Monitor $monitor): ?Incident
    {
        $incident = $this->em->createQuery('SELECT i FROM '.Incident::class." i WHERE i.sourceType = 'monitor' AND i.sourceId = :id AND i.state <> 'resolved' ORDER BY i.startedAt DESC")
            ->setParameter('id', $monitor->getId())->setMaxResults(1)->getOneOrNullResult();

        return $incident;
    }

    /** @param list<string> $down */
    private function open(Monitor $monitor, array $down, \DateTimeImmutable $now): Incident
    {
        $incident = new Incident('monitor', $monitor->getId(), 'critical', $monitor->getName(), $monitor->customerId() ?: null, $monitor->subscriptionId(), $monitor->getEnvironmentId(), $now, $down);
        $this->em->persist($incident);
        $this->em->flush();
        $this->events->publish('monitor.down', [
            'monitor' => $monitor->getName(), 'target' => self::target($monitor), 'since' => $now->format('Y-m-d\TH:i:s\Z'), 'locations' => $this->locationNames($down),
        ], $this->ids($monitor, $incident), 'monitor.down:'.$incident->getId());

        return $incident;
    }

    private function close(Monitor $monitor, Incident $incident, \DateTimeImmutable $now): void
    {
        $incident->resolve($now);
        $this->em->flush();
        $this->events->publish('monitor.up', ['monitor' => $monitor->getName(), 'target' => self::target($monitor), 'downSeconds' => $incident->durationSeconds()], $this->ids($monitor, $incident), 'monitor.up:'.$incident->getId());
    }

    private function warnTls(Monitor $monitor, ProbeResult $result, \DateTimeImmutable $now): void
    {
        $days = $result->tlsDaysLeft;
        $threshold = (int) ($monitor->getSpec()['tlsWarnDays'] ?? $this->settings->int('tlsWarnDays'));
        if ($days === null || $days >= $threshold || $monitor->isPaused() || $monitor->getTlsWarnedOn() === ($day = $now->format('Y-m-d'))) {
            return;
        }
        $monitor->warnedOn($day);
        $this->em->flush();
        $this->events->publish('monitor.tls_expiring', ['monitor' => $monitor->getName(), 'host' => (string) ($monitor->getSpec()['host'] ?? parse_url((string) ($monitor->getSpec()['url'] ?? ''), PHP_URL_HOST)), 'days' => $days], $this->ids($monitor, null), 'monitor.tls_expiring:'.$monitor->getId().':'.$day);
    }

    /** @return array<string, string> */
    private function ids(Monitor $monitor, ?Incident $incident): array
    {
        return array_filter([
            'monitorId' => $monitor->getId(),
            'incidentId' => $incident?->getId(),
            'customerId' => $monitor->customerId() ?: null,
            'subscriptionId' => $monitor->subscriptionId(),
            'environmentId' => $monitor->getEnvironmentId(),
        ]);
    }

    /** @param list<string> $ids */
    private function locationNames(array $ids): string
    {
        $names = [];
        foreach ($ids as $id) {
            $names[] = $this->em->find(MonitorLocation::class, $id)?->getName() ?? $id;
        }

        return implode(', ', $names);
    }

    public static function target(Monitor $monitor): string
    {
        $spec = $monitor->getSpec();
        if (isset($spec['url'])) {
            $parts = parse_url((string) $spec['url']);

            return ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return (string) ($spec['host'] ?? '').(isset($spec['port']) ? ':'.$spec['port'] : '');
    }
}
