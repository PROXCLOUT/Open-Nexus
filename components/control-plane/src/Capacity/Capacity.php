<?php

declare(strict_types=1);

namespace App\Capacity;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Entity\PolicyException;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Event\Events;
use App\Metrics\MetricSampler;
use App\Metrics\MetricQuery;
use App\Metrics\MetricTarget;
use App\Plan\Limits;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The capacity calculation of contracts/capacity.md: `allocatable = total × overcommit − systemReserved`, `allocated` = sum of the effective
 * limits of all projects on the node (minimum of server, subscription and project), `used` from the metrics. The allocation, never the
 * usage, decides about warnings and the refusal (`422 capacity.exceeded`, unless an exception `capacity.allocatable` covers it).
 */
final class Capacity
{
    public const EXCEPTION_RULE = 'capacity.allocatable';
    /** Disk of a node that has not reported its size yet (development hosts): assumed, and the preview says `capacity.no_measurements` */
    private const ASSUMED_DISK_GB = 500;
    private const GB = 1073741824;

    /** resource => [limit key, unit, overcommit key] */
    public const RESOURCES = [
        'cpu' => ['cpu', 'cores', 'cpu'],
        'memory' => ['memoryMB', 'MB', 'memory'],
        'disk' => ['diskGB', 'GB', 'disk'],
        'build_cpu' => ['buildCpu', 'cores', 'cpu'],
        'build_memory' => ['buildMemoryMB', 'MB', 'memory'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CapacitySettings $settings,
        private readonly MetricSampler $sampler,
        private readonly MetricQuery $metrics,
        private readonly Events $events,
        private readonly Access $access,
    ) {
    }

    /** @return array<string, mixed> `NodeCapacity` */
    public function node(Node $node): array
    {
        $allocated = $this->allocated($node);
        $resources = [];
        foreach (self::RESOURCES as $resource => $_) {
            $resources[] = $this->resource($node, $resource, $allocated[$resource]);
        }

        return ['nodeId' => $node->getId(), 'resources' => $resources];
    }

    /**
     * What a change would do (contracts/capacity.md "Vorschau"). Operators get node, absolute values and optionally the breakdown;
     * everybody else gets percentages of the allocatable capacity without names.
     *
     * @param array<string, int|float>|null $selectionAfter limits of the element after the change (null = nothing changes)
     * @param array<string, int|float>|null $selectionNow   what the element holds on the node now
     *
     * @return array<string, mixed> `CapacityPreview`
     */
    public function preview(Node $node, ?array $selectionNow, ?array $selectionAfter, bool $operator, bool $breakdown, array $excludeProjectIds = []): array
    {
        $allocated = $this->allocated($node);
        $others = $this->allocated($node, $excludeProjectIds);
        $resources = [];
        foreach (self::RESOURCES as $resource => [$key]) {
            $base = $this->resource($node, $resource, $allocated[$resource]);
            $now = (float) ($selectionNow[$key] ?? 0);
            $selection = (float) ($selectionAfter[$key] ?? $now);
            $after = $others[$resource] + $selection;
            $allocatable = $base['allocatable'];
            $pct = $allocatable > 0 ? $after / $allocatable * 100 : ($after > 0 ? 100.0 : 0.0);
            $status = $this->status($pct);
            $warnings = [];
            if ($status === 'critical') {
                $warnings[] = ['code' => 'capacity.exceeded', 'params' => ['resource' => $resource, 'pct' => round($pct, 1)] + ($operator ? ['over' => round($after - $allocatable, 2)] : [])];
            } elseif ($status === 'warning') {
                $warnings[] = ['code' => 'capacity.near_limit', 'params' => ['resource' => $resource, 'pct' => round($pct, 1)]];
            }
            $base['used'] === null && $warnings[] = ['code' => 'capacity.no_measurements', 'params' => ['resource' => $resource]];
            in_array($resource, ['build_cpu', 'build_memory'], true) && $status !== 'ok' && $warnings[] = ['code' => 'capacity.build_pool_tight', 'params' => ['resource' => $resource]];

            $row = [
                'resource' => $resource,
                'unit' => $base['unit'],
                'allocatedBefore' => (float) $allocated[$resource],
                'allocatedAfter' => $after,
                'selection' => $selection,
                'others' => (float) $others[$resource],
                'systemReserved' => $base['systemReserved'],
                'free' => $allocatable - $after,
                'used' => $base['used'],
                'pctAfter' => round($pct, 1),
                'status' => $status,
                'warnings' => $warnings,
            ];
            if (!$operator) {
                $row = $this->anonymize($row, $allocatable);
            } elseif ($breakdown) {
                $row['breakdown'] = $this->breakdown($node, $key, $excludeProjectIds);
            }
            $resources[] = $row;
        }

        return ['nodeId' => $operator ? $node->getId() : null, 'anonymized' => !$operator, 'resources' => $resources];
    }

    /**
     * Refuses an allocation that grows beyond `allocatable` of a node (unless an exception covers it). Reductions are always fine.
     *
     * @param list<array{node: Node, before: array<string, int|float>|null, after: array<string, int|float>|null, project?: ?Project, subscription?: ?Subscription}> $changes
     *
     * @throws ProblemException 422 capacity.exceeded
     */
    public function assertRoom(array $changes): void
    {
        $byNode = [];
        foreach ($changes as $change) {
            $byNode[$change['node']->getId()][] = $change;
        }
        foreach ($byNode as $items) {
            $node = $items[0]['node'];
            if (!$this->known($node)) {
                continue; // a node that has not reported its hardware yet has no known capacity: nothing to refuse against
            }
            $allocated = $this->allocated($node);
            foreach (self::RESOURCES as $resource => [$key]) {
                $delta = 0.0;
                foreach ($items as $c) {
                    $delta += (float) ($c['after'][$key] ?? 0) - (float) ($c['before'][$key] ?? 0);
                }
                if ($delta <= 0) {
                    continue;
                }
                $allocatable = $this->resource($node, $resource, $allocated[$resource])['allocatable'];
                $over = $allocated[$resource] + $delta - $allocatable;
                if ($over > 1e-9 && !$this->excepted($node, $items)) {
                    $operator = $this->access->grants()->operator;
                    $pending = $resource === 'disk' ? $this->pendingDisk($node) : 0.0;
                    throw new ProblemException(422, $operator && $pending > 0 ? 'capacity.exceeded_pending' : 'capacity.exceeded', $operator
                        ? ['resource' => $resource, 'over' => round($over, 2), 'unit' => self::RESOURCES[$resource][1], 'pending' => round($pending, 1), 'nodeId' => $node->getId()]
                        : ['resource' => $resource, 'over' => $allocatable > 0 ? round($over / $allocatable * 100, 1) : 100, 'unit' => '%']);
                }
            }
        }
    }

    /**
     * `plan.capacity_warning` steps for the plan of a change: one per resource that is `warning` or `critical` afterwards.
     *
     * @param list<array{node: Node, before: array<string, int|float>|null, after: array<string, int|float>|null}> $changes
     *
     * @return list<array{string, array<string, scalar|null>}>
     */
    public function planSteps(array $changes): array
    {
        $steps = [];
        foreach ($changes as $c) {
            if (!$this->known($c['node'])) {
                continue;
            }
            $allocated = $this->allocated($c['node']);
            foreach (self::RESOURCES as $resource => [$key]) {
                $after = $allocated[$resource] - (float) ($c['before'][$key] ?? 0) + (float) ($c['after'][$key] ?? 0);
                $allocatable = $this->resource($c['node'], $resource, $allocated[$resource])['allocatable'];
                $pct = $allocatable > 0 ? $after / $allocatable * 100 : 100.0;
                if ($this->status($pct) !== 'ok' && ($after > $allocated[$resource])) {
                    $steps[] = ['plan.capacity_warning', ['resource' => $resource, 'pctAfter' => round($pct, 1), 'status' => $this->status($pct)]];
                }
            }
        }

        return $steps;
    }

    /** `capacity.warning|critical` for every node and resource at or above the thresholds, once per day (run by `nexus:reconcile`) */
    public function notify(): int
    {
        $count = 0;
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $allocated = $this->allocated($node);
            foreach (self::RESOURCES as $resource => [, $unit]) {
                $r = $this->resource($node, $resource, $allocated[$resource]);
                $pct = $r['allocatable'] > 0 ? $r['allocated'] / $r['allocatable'] * 100 : 0;
                if ($r['status'] === 'ok') {
                    continue;
                }
                $key = $r['status'] === 'critical' ? 'capacity.critical' : 'capacity.warning';
                $this->events->publish($key, ['node' => $node->getName(), 'resource' => $resource, 'pct' => round($pct), 'allocated' => round($r['allocated'], 1).' '.$unit, 'allocatable' => round($r['allocatable'], 1).' '.$unit], ['nodeId' => $node->getId()], $key.':'.$node->getId().':'.$resource.':'.date('Y-m-d'))
                    && ++$count;
            }
        }

        return $count;
    }

    /** @return array<string, float> allocation per resource (sum of the effective limits of the projects on the node) */
    public function allocated(Node $node, array $excludeProjectIds = []): array
    {
        $sum = array_fill_keys(array_keys(self::RESOURCES), 0.0);
        foreach ($this->em->getRepository(Project::class)->findBy(['node' => $node]) as $project) {
            if (in_array($project->getId(), $excludeProjectIds, true)) {
                continue;
            }
            $limits = $project->effectiveLimits();
            foreach (self::RESOURCES as $resource => [$key]) {
                // a project in deletion has stopped cells: CPU and memory are free, its data still occupies the disk until
                // the purge (found on the first real host: new projects were refused although only deleted ones held the room)
                if ($project->isPendingDeletion() && $resource !== 'disk') {
                    continue;
                }
                $sum[$resource] += (float) ($limits[$key] ?? 0);
            }
        }

        return $sum;
    }

    /** Disk (GB) still held by projects in deletion: freed by "endgültig löschen" */
    private function pendingDisk(Node $node): float
    {
        $sum = 0.0;
        foreach ($this->em->getRepository(Project::class)->findBy(['node' => $node]) as $project) {
            $project->isPendingDeletion() && $sum += (float) ($project->effectiveLimits()['diskGB'] ?? 0);
        }

        return $sum;
    }

    /**
     * @return array<string, mixed> `NodeCapacityResource`
     */
    public function resource(Node $node, string $resource, float $allocated): array
    {
        [, $unit, $ratioKey] = self::RESOURCES[$resource];
        $settings = $this->settings->get();
        $info = $node->toArray(0);
        $cores = max(1, (int) ($info['cpuCount'] ?? 1));
        $memoryMB = (float) ($info['memoryTotalMB'] ?? 0);
        $totals = $this->sampler->totals($node);
        $diskGB = isset($totals['diskTotalBytes']) ? round($totals['diskTotalBytes'] / self::GB, 1) : (float) self::ASSUMED_DISK_GB;
        $isCpu = in_array($resource, ['cpu', 'build_cpu'], true);
        $isMemory = in_array($resource, ['memory', 'build_memory'], true);
        $total = $isCpu ? (float) $cores : ($isMemory ? $memoryMB : $diskGB);
        $reserveKey = $isCpu ? 'cpu' : ($isMemory ? 'memory' : 'disk');
        $reserved = (float) ($settings['systemReserved'][$reserveKey] ?? ($isCpu ? ($cores <= 2 ? 0.5 : 1.0) : ($isMemory ? max(512.0, round($memoryMB / 10)) : max(5.0, round($diskGB / 10)))));
        $ratio = (float) $settings['overcommit'][$ratioKey];
        $allocatable = $total * $ratio - $reserved;
        $pct = $allocatable > 0 ? $allocated / $allocatable * 100 : ($allocated > 0 ? 100.0 : 0.0);

        return [
            'resource' => $resource,
            'unit' => $unit,
            'total' => $total,
            'systemReserved' => $reserved,
            'allocated' => $allocated,
            'used' => $this->used($node, $resource, $cores),
            'overcommitRatio' => $ratio,
            'allocatable' => $allocatable,
            'status' => $this->status($pct),
            'warnAtPct' => $settings['warnAtPct'],
        ];
    }

    private function used(Node $node, string $resource, int $cores): ?float
    {
        $metric = ['cpu' => 'cpu', 'memory' => 'memory', 'disk' => 'disk'][$resource] ?? null;
        if ($metric === null) {
            return null;
        }
        $latest = $this->metrics->latest(new MetricTarget('node', $node->getId(), $node->getName(), 'node', [$node->getId()]), $metric, time());
        if ($latest === null) {
            return null;
        }

        return round(match ($metric) {
            'cpu' => $latest[1] / 100,
            'memory' => $latest[1] / 1048576,
            'disk' => $latest[1] / self::GB,
        }, 2);
    }

    private function known(Node $node): bool
    {
        $info = $node->toArray(0);

        return isset($info['cpuCount'], $info['memoryTotalMB']);
    }

    private function status(float $pct): string
    {
        return $pct >= 100 ? 'critical' : ($pct >= $this->settings->warnAtPct() ? 'warning' : 'ok');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed> every value as percent of the allocatable capacity
     */
    private function anonymize(array $row, float $allocatable): array
    {
        $pct = static fn (?float $v): ?float => $v === null ? null : ($allocatable > 0 ? round($v / $allocatable * 100, 1) : 0.0);
        foreach (['allocatedBefore', 'allocatedAfter', 'selection', 'others', 'systemReserved', 'free', 'used'] as $field) {
            $row[$field] = $pct($row[$field]);
        }
        $row['unit'] = 'percent';

        return $row;
    }

    /** @return list<array<string, mixed>> the ten largest other allocations and the rest */
    private function breakdown(Node $node, string $key, array $excludeProjectIds): array
    {
        $rows = [];
        foreach ($this->em->getRepository(Project::class)->findBy(['node' => $node]) as $project) {
            if (in_array($project->getId(), $excludeProjectIds, true)) {
                continue;
            }
            $rows[] = ['subscriptionId' => $project->subscriptionId(), 'projectId' => $project->getId(), 'name' => $project->getName(), 'value' => (float) ($project->effectiveLimits()[$key] ?? 0)];
        }
        usort($rows, static fn (array $a, array $b) => $b['value'] <=> $a['value']);
        $top = array_slice($rows, 0, 10);
        $rest = array_sum(array_column(array_slice($rows, 10), 'value'));
        $rest > 0 && $top[] = ['subscriptionId' => null, 'projectId' => null, 'name' => null, 'value' => (float) $rest, 'rest' => true];

        return $top;
    }

    /** An active exception `capacity.allocatable` covers server-wide, the node, or the subscription/project of every change */
    private function excepted(Node $node, array $items): bool
    {
        $exceptions = array_filter($this->em->getRepository(PolicyException::class)->findBy(['ruleId' => self::EXCEPTION_RULE]), static fn (PolicyException $e) => $e->isActive());
        foreach ($exceptions as $e) {
            if ($e->getScopeType() === 'server' || ($e->getScopeType() === 'node' && $e->getScopeId() === $node->getId())) {
                return true;
            }
        }
        foreach ($items as $c) {
            $covered = false;
            foreach ($exceptions as $e) {
                $covered = $covered
                    || ($e->getScopeType() === 'project' && isset($c['project']) && $e->getScopeId() === $c['project']->getId())
                    || ($e->getScopeType() === 'subscription' && isset($c['subscription']) && $e->getScopeId() === $c['subscription']->getId());
            }
            if (!$covered) {
                return false;
            }
        }

        return $items !== [];
    }

    /**
     * The changes of all projects of a subscription when its plan or its overrides change.
     *
     * @param array<string, int|float>|null      $planLimits
     * @param array<string, int|float|null>|null $overrides
     *
     * @return list<array{node: Node, before: array<string, int|float>, after: array<string, int|float>, project: Project, subscription: Subscription}>
     */
    public function subscriptionChanges(Subscription $subscription, ?array $planLimits, ?array $overrides): array
    {
        $changes = [];
        foreach ($this->em->getRepository(Project::class)->findBy(['subscription' => $subscription]) as $project) {
            $changes[] = ['node' => $project->getNode(), 'before' => $project->effectiveLimits(), 'after' => self::limitsOf($project, $planLimits, $overrides, null), 'project' => $project, 'subscription' => $subscription];
        }

        return $changes;
    }

    /**
     * The capacity-relevant limits of a project under a hypothetical plan and overrides.
     *
     * @param array<string, int|float>|null      $planLimits       null = the plan of the subscription
     * @param array<string, int|float|null>|null $subscriptionOver null = the overrides of the subscription
     * @param array<string, int|float|null>|null $projectOver      null = the overrides of the project
     *
     * @return array<string, int|float>
     */
    public static function limitsOf(Project $project, ?array $planLimits, ?array $subscriptionOver, ?array $projectOver): array
    {
        $subscription = $project->getSubscription();
        $ceiling = Limits::effective($planLimits ?? $subscription->getPlan()->getLimits(), $subscriptionOver ?? $subscription->getLimitOverrides());
        $effective = Limits::effective($ceiling, $projectOver ?? $project->getLimitOverrides());
        $out = [];
        foreach (self::RESOURCES as [$key]) {
            $out[$key] = min($effective[$key] ?? 0, $ceiling[$key] ?? 0);
        }

        return $out;
    }
}
