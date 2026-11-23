<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ProblemException;
use App\Entity\Incident;
use App\Entity\Monitor;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Availability of a monitor (`MonitorUptime`). A minute counts as down when the majority of the locations that reported in it say `down`
 * (with one location, that one). Run-now checks never count. Outages and their duration come from the incidents of the monitor.
 */
final readonly class Uptime
{
    public const RANGES = ['24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000];
    /** range => bucket seconds of the timeline */
    private const BUCKET = ['24h' => 3600, '7d' => 21600, '30d' => 86400, '90d' => 86400];

    private Connection $db;

    public function __construct(private EntityManagerInterface $em)
    {
        $this->db = $em->getConnection();
    }

    /** @return array<string, mixed> */
    public function forMonitor(Monitor $monitor, string $range, int $now): array
    {
        $seconds = self::RANGES[$range] ?? throw ProblemException::invalid('range', 'one of 24h, 7d, 30d, 90d');
        $from = $now - $seconds;
        $slots = $this->slots($monitor->getId(), $from, $now);
        $total = array_sum(array_column($slots, 'n'));
        $down = array_sum(array_column($slots, 'down'));

        $bucket = self::BUCKET[$range];
        $timeline = [];
        for ($t = intdiv($from, $bucket) * $bucket; $t < $now; $t += $bucket) {
            $timeline[$t] = ['n' => 0, 'down' => 0, 'ms' => []];
        }
        foreach ($slots as $slot) {
            $b = intdiv($slot['ts'], $bucket) * $bucket;
            if (isset($timeline[$b])) {
                $timeline[$b]['n'] += $slot['n'];
                $timeline[$b]['down'] += $slot['down'];
                $slot['ms'] === null || $timeline[$b]['ms'][] = $slot['ms'];
            }
        }

        return [
            'range' => $range,
            'uptimePercent' => $total === 0 ? null : round(($total - $down) / $total * 100, 3),
            'outages' => $this->outages($monitor->getId(), $from, $now)['count'],
            'downSeconds' => $this->outages($monitor->getId(), $from, $now)['seconds'],
            'responseMs' => $this->responseTimes($monitor->getId(), $from, $now),
            'timeline' => array_values(array_map(static fn (int $t, array $b) => [
                't' => gmdate('Y-m-d\TH:i:s\Z', $t),
                'uptimePercent' => $b['n'] === 0 ? null : round(($b['n'] - $b['down']) / $b['n'] * 100, 3),
                'responseMs' => $b['ms'] === [] ? null : round(array_sum($b['ms']) / count($b['ms']), 1),
            ], array_keys($timeline), $timeline)),
        ];
    }

    /** @return float|null availability in percent of the last 24 hours */
    public function percent24h(Monitor $monitor, int $now): ?float
    {
        $slots = $this->slots($monitor->getId(), $now - 86400, $now);
        $total = array_sum(array_column($slots, 'n'));

        return $total === 0 ? null : round(($total - array_sum(array_column($slots, 'down'))) / $total * 100, 3);
    }

    /** @return list<array{ts: int, n: int, down: int, ms: float|null}> one entry per minute with results */
    private function slots(string $monitorId, int $from, int $to): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT (ts / 60) AS slot, COUNT(*) AS n, SUM(CASE WHEN ok = :no THEN 1 ELSE 0 END) AS failed, AVG(CASE WHEN ok = :yes THEN response_ms END) AS ms
             FROM monitor_results WHERE monitor_id = :m AND manual = :no AND ts >= :from AND ts < :to GROUP BY (ts / 60)',
            ['m' => $monitorId, 'from' => $from, 'to' => $to, 'yes' => true, 'no' => false],
            ['yes' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'no' => \Doctrine\DBAL\ParameterType::BOOLEAN],
        );

        return array_map(static fn (array $r) => [
            'ts' => (int) $r['slot'] * 60,
            'n' => 1,
            'down' => (int) $r['failed'] * 2 > (int) $r['n'] ? 1 : 0,
            'ms' => $r['ms'] === null ? null : (float) $r['ms'],
        ], $rows);
    }

    /** @return array{count: int, seconds: int} */
    private function outages(string $monitorId, int $from, int $now): array
    {
        $count = 0;
        $seconds = 0;
        /** @var list<Incident> $incidents */
        $incidents = $this->em->getRepository(Incident::class)->findBy(['sourceType' => 'monitor', 'sourceId' => $monitorId]);
        foreach ($incidents as $incident) {
            $end = ($incident->getResolvedAt() ?? new \DateTimeImmutable('@'.$now))->getTimestamp();
            $start = $incident->getStartedAt()->getTimestamp();
            if ($end < $from || $start > $now) {
                continue;
            }
            ++$count;
            $seconds += max(0, min($end, $now) - max($start, $from));
        }

        return ['count' => $count, 'seconds' => $seconds];
    }

    /** @return array{avg: float|null, p95: float|null} of the successful checks */
    private function responseTimes(string $monitorId, int $from, int $to): array
    {
        $params = ['m' => $monitorId, 'from' => $from, 'to' => $to, 'yes' => true, 'no' => false];
        $types = ['yes' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'no' => \Doctrine\DBAL\ParameterType::BOOLEAN];
        $where = 'monitor_id = :m AND manual = :no AND ok = :yes AND response_ms IS NOT NULL AND ts >= :from AND ts < :to';
        $n = (int) $this->db->fetchOne("SELECT COUNT(*) FROM monitor_results WHERE {$where}", $params, $types);
        if ($n === 0) {
            return ['avg' => null, 'p95' => null];
        }
        $avg = (float) $this->db->fetchOne("SELECT AVG(response_ms) FROM monitor_results WHERE {$where}", $params, $types);
        $p95 = (float) $this->db->fetchOne("SELECT response_ms FROM monitor_results WHERE {$where} ORDER BY response_ms ASC LIMIT 1 OFFSET ".max(0, (int) ceil($n * 0.95) - 1), $params, $types);

        return ['avg' => round($avg, 1), 'p95' => $p95];
    }
}
