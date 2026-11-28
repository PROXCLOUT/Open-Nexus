<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Entity\Environment;
use App\Entity\Node;
use App\Entity\Service;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Samples every online node with `metrics.sample` (`nexus:metrics:sample`, every 30 s in dev): counters become rates (a counter that goes
 * backwards is a reset: that interval is a gap, never a negative value), cells and services are mapped to environments and services.
 * A nexusd without `metrics.sample` still delivers memory of the node from `host.info`.
 */
final class MetricSampler
{
    private const COUNTERS = 'metrics.counters';
    private const TOTALS = 'metrics.totals.';
    /** Counters not seen for this long are forgotten (deleted cells) */
    private const COUNTER_TTL = 3600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NexusdClients $clients,
        private readonly MetricStore $store,
        private readonly Settings $settings,
    ) {
    }

    /** @return int number of points written */
    public function run(?int $now = null): int
    {
        $now ??= time();
        $ts = intdiv($now, 15) * 15;
        $counters = $this->settings->getJson(self::COUNTERS) ?? [];
        $seen = [];
        $points = [];
        $environments = [];
        foreach ($this->em->getRepository(Environment::class)->findAll() as $environment) {
            $environments[$environment->cellId()] = $environment;
        }
        $services = [];
        foreach ($this->em->getRepository(Service::class)->findAll() as $service) {
            $services[$service->getEnvironment()->getId().'/'.$service->getWorkload()] = $service;
        }

        foreach ($this->em->getRepository(Node::class)->findBy(['status' => ['online', 'draining']]) as $node) {
            try {
                $sample = $this->sample($node);
            } catch (NexusdException) {
                continue; // node unreachable: a gap, the NodeMonitor takes care of the status
            }
            $rate = function (string $scope, string $target, string $metric, int|float $value, float $factor = 1.0) use (&$counters, &$seen, &$points, $now, $ts): void {
                $key = "{$scope}:{$target}:{$metric}";
                $seen[$key] = true;
                $previous = $counters[$key] ?? null;
                $counters[$key] = [$now, $value];
                if ($previous === null || $now <= $previous[0] || $value < $previous[1]) {
                    return; // first value or counter reset
                }
                $points[] = ['scope' => $scope, 'target' => $target, 'metric' => $metric, 'ts' => $ts, 'value' => ($value - $previous[1]) / ($now - $previous[0]) * $factor];
            };
            $put = static function (string $scope, string $target, string $metric, int|float $value) use (&$points, $ts): void {
                $points[] = ['scope' => $scope, 'target' => $target, 'metric' => $metric, 'ts' => $ts, 'value' => (float) $value];
            };

            $n = $sample['node'] ?? [];
            isset($n['cpuPercent']) && $put('node', $node->getId(), 'cpu', $n['cpuPercent']);
            isset($n['memoryUsedBytes']) && $put('node', $node->getId(), 'memory', $n['memoryUsedBytes']);
            isset($n['diskUsedBytes']) && $put('node', $node->getId(), 'disk', $n['diskUsedBytes']);
            isset($n['load1']) && $put('node', $node->getId(), 'load', $n['load1']);
            isset($n['netInBytes']) && $rate('node', $node->getId(), 'net_in', $n['netInBytes']);
            isset($n['netOutBytes']) && $rate('node', $node->getId(), 'net_out', $n['netOutBytes']);
            $this->settings->setJson(self::TOTALS.$node->getId(), array_filter([
                'memoryTotalBytes' => $n['memoryTotalBytes'] ?? null,
                'diskTotalBytes' => $n['diskTotalBytes'] ?? null,
            ], static fn ($v) => $v !== null));

            foreach ($sample['cells'] ?? [] as $cell) {
                $environment = $environments[$cell['cell'] ?? ''] ?? null;
                if ($environment === null) {
                    continue; // not a customer environment (platform cell, drift): no customer metrics
                }
                $id = $environment->getId();
                isset($cell['cpuSeconds']) && $rate('environment', $id, 'cpu', $cell['cpuSeconds'], 100.0);
                isset($cell['memoryUsedBytes']) && $put('environment', $id, 'memory', $cell['memoryUsedBytes']);
                isset($cell['diskUsedBytes']) && $put('environment', $id, 'disk', $cell['diskUsedBytes']);
                isset($cell['netInBytes']) && $rate('environment', $id, 'net_in', $cell['netInBytes']);
                isset($cell['netOutBytes']) && $rate('environment', $id, 'net_out', $cell['netOutBytes']);
                foreach ($cell['services'] ?? [] as $s) {
                    $service = $services[$id.'/'.($s['service'] ?? '')] ?? null;
                    if ($service === null) {
                        continue;
                    }
                    isset($s['cpuSeconds']) && $rate('service', $service->getId(), 'cpu', $s['cpuSeconds'], 100.0);
                    isset($s['memoryUsedBytes']) && $put('service', $service->getId(), 'memory', $s['memoryUsedBytes']);
                }
            }
        }

        $this->settings->setJson(self::COUNTERS, array_filter($counters, static fn (array $c, string $key) => isset($seen[$key]) || $now - $c[0] < self::COUNTER_TTL, ARRAY_FILTER_USE_BOTH));
        $this->store->write($points);
        $this->store->maintain($now);

        return count($points);
    }

    /** Hardware totals the node reported with its last sample: `memoryTotalBytes`, `diskTotalBytes` (capacity, limit lines) */
    public function totals(Node $node): array
    {
        return $this->settings->getJson(self::TOTALS.$node->getId()) ?? [];
    }

    /** @return array<string, mixed> */
    private function sample(Node $node): array
    {
        $client = $this->clients->for($node);
        try {
            return $client->call('metrics.sample');
        } catch (NexusdException $e) {
            if ($e->isRetryable()) {
                throw $e;
            }
        }
        // a nexusd that does not know `metrics.sample` yet: memory of the node is all `host.info` offers
        $info = $client->call('host.info');

        return ['node' => array_filter([
            'memoryUsedBytes' => isset($info['memoryUsedMB']) ? $info['memoryUsedMB'] * 1048576 : null,
            'memoryTotalBytes' => isset($info['memoryTotalMB']) ? $info['memoryTotalMB'] * 1048576 : null,
        ], static fn ($v) => $v !== null), 'cells' => []];
    }
}
