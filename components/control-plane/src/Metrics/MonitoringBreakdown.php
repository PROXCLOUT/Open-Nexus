<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `GET /metrics/monitoring`: the operator's monitoring view of the whole server (contracts/metrics.md "Monitoring"). One level of the
 * hierarchy customer → subscription → project → environment → service, every row with CPU, RAM, disk, network and (if the edge
 * measures it) requests, the share of the whole server and a sparkline. Aggregated rows are sums of their environments in the metric
 * store (per-cell metrics, summed on the server, LTTB downsampled). Everything in deletion is listed separately in `pendingItems` and
 * is not counted: not in the sums of its parents, not in `top`, not in the server share of the live rows.
 */
final readonly class MonitoringBreakdown
{
    public const LEVELS = ['customer', 'subscription', 'project', 'environment', 'service'];
    public const SORTS = ['cpu', 'memory', 'disk', 'net_in', 'net_out', 'requests'];
    private const MAX_ROWS = 200;
    private const MB = 1048576;
    private const GB = 1073741824;
    private const GONE = ['pending_deletion', 'deleting'];

    public function __construct(private EntityManagerInterface $em, private MetricScopes $scopes, private MetricQuery $query)
    {
    }

    /**
     * @return array<string, mixed> `MonitoringBreakdown`
     *
     * @throws ProblemException
     */
    public function run(string $level, ?string $parentId, string $range, string $sort, ?int $top, int $now): array
    {
        in_array($level, self::LEVELS, true) || throw ProblemException::invalid('level', 'one of '.implode(', ', self::LEVELS));
        in_array($sort, self::SORTS, true) || throw ProblemException::invalid('sort', 'one of '.implode(', ', self::SORTS));
        isset(MetricQuery::RANGES[$range]) || throw ProblemException::invalid('range', 'one of 1h, 24h, 7d, 30d');
        $top === null || ($top >= 1 && $top <= self::MAX_ROWS) || throw ProblemException::invalid('top', 'range 1..'.self::MAX_ROWS);
        $parentId === null || $level !== 'customer' || throw ProblemException::invalid('parentId', 'a customer has no parent');

        $server = $this->server($now);
        $candidates = $this->candidates($level, $parentId);
        $from = $now - MetricQuery::RANGES[$range];

        // pre-pass: the sort value of every row (one cheap "newest value" lookup each), so the full series are only read for the rows shown
        foreach ($candidates as &$c) {
            $c['sortValue'] = $c['target']->targets === [] ? null : ($this->query->latest($c['target'], $sort, $now)[1] ?? null);
        }
        unset($c);
        $live = array_values(array_filter($candidates, static fn (array $c) => !$c['pending']));
        $pending = array_values(array_filter($candidates, static fn (array $c) => $c['pending']));
        $bySort = static fn (array $a, array $b) => ($b['sortValue'] ?? -1) <=> ($a['sortValue'] ?? -1) ?: strcmp($a['label'], $b['label']);
        usort($live, $bySort);
        usort($pending, $bySort);
        $truncated = count($live) > ($top ?? self::MAX_ROWS) || count($pending) > self::MAX_ROWS;
        $live = array_slice($live, 0, $top ?? self::MAX_ROWS);
        $pending = array_slice($pending, 0, self::MAX_ROWS);

        $row = fn (array $c) => $this->row($c, $level, $from, $now, $server);
        $items = array_map($row, $live);

        return [
            'level' => $level,
            'parent' => $parentId === null ? null : $this->parent($level, $parentId),
            'range' => $range,
            'sort' => $sort,
            'truncated' => $truncated,
            'server' => $server['out'],
            'totals' => $this->totals($items),
            'items' => $items,
            'pendingItems' => array_map($row, $pending),
        ];
    }

    /**
     * Rows of one level below the parent, with the targets whose store values they sum.
     *
     * @return list<array<string, mixed>>
     */
    private function candidates(string $level, ?string $parentId): array
    {
        $environments = $this->em->getRepository(Environment::class)->findAll();
        $envInfo = [];
        foreach ($environments as $e) {
            $project = $e->getProject();
            $subscription = $project->getSubscription();
            $envInfo[$e->getId()] = [
                'env' => $e, 'project' => $project, 'subscription' => $subscription, 'customer' => $subscription->getCustomer(),
                'pending' => $e->isPendingDeletion() || $project->isPendingDeletion() || in_array($subscription->getStatus(), self::GONE, true),
            ];
        }
        // service rows come from the services themselves
        $groups = []; // key => ['entity' =>, 'envs' => [id => pending], 'context' => []]
        if ($level === 'service') {
            foreach ($this->em->getRepository(Service::class)->findAll() as $sv) {
                $i = $envInfo[$sv->getEnvironment()->getId()] ?? null;
                if ($i === null || !$this->inParent($level, $parentId, $i, $sv)) {
                    continue;
                }
                $groups[$sv->getId()] = ['entity' => $sv, 'label' => $sv->getName(), 'envs' => [], 'pending' => $i['pending'], 'serviceId' => $sv->getId(), 'context' => $this->context($i)];
            }
        } else {
            foreach ($envInfo as $id => $i) {
                if (!$this->inParent($level, $parentId, $i, null)) {
                    continue;
                }
                $entity = match ($level) {
                    'customer' => $i['customer'], 'subscription' => $i['subscription'], 'project' => $i['project'], default => $i['env'],
                };
                $key = $entity->getId();
                $groups[$key] ??= ['entity' => $entity, 'label' => $entity->getName(), 'envs' => [], 'pending' => false, 'context' => $this->context($i, $level), 'pendingEnvs' => 0, 'liveEnvs' => 0];
                $groups[$key]['envs'][$id] = $i['pending'];
                $i['pending'] ? ++$groups[$key]['pendingEnvs'] : ++$groups[$key]['liveEnvs'];
            }
            // a row whose every environment is in deletion is itself a deleted one (shown separately)
            foreach ($groups as &$g) {
                $g['pending'] = $g['liveEnvs'] === 0 && $g['pendingEnvs'] > 0;
            }
            unset($g);
            // projects and subscriptions without any environment yet are live rows with nothing measured
            if (in_array($level, ['subscription', 'project'], true)) {
                $class = $level === 'project' ? Project::class : Subscription::class;
                foreach ($this->em->getRepository($class)->findAll() as $entity) {
                    $this->emptyRowAllowed($level, $parentId, $entity) && !isset($groups[$entity->getId()])
                        && $groups[$entity->getId()] = ['entity' => $entity, 'label' => $entity->getName(), 'envs' => [], 'pending' => in_array($entity->getStatus(), self::GONE, true), 'context' => $this->contextOf($entity), 'pendingEnvs' => 0, 'liveEnvs' => 0];
                }
            }
        }

        $out = [];
        foreach ($groups as $id => $g) {
            $entity = $g['entity'];
            $pendingRow = $g['pending'];
            $envIds = $level === 'service' ? [] : array_keys(array_filter($g['envs'], static fn (bool $p) => $p === $pendingRow));
            $target = $level === 'service'
                ? new MetricTarget('service', $id, $g['label'], 'service', [$id])
                : new MetricTarget($level, $id, $g['label'], 'environment', $envIds, $this->limits($entity));
            $out[] = [
                'id' => $id, 'label' => $g['label'], 'pending' => $pendingRow, 'target' => $target, 'context' => $g['context'],
                'pendingEnvironments' => $level === 'service' ? 0 : ($pendingRow ? 0 : $g['pendingEnvs']),
                'environments' => $level === 'service' ? null : count($envIds),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $i */
    private function inParent(string $level, ?string $parentId, array $i, ?Service $service): bool
    {
        if ($parentId === null) {
            return true;
        }

        return match ($level) {
            'subscription' => $i['customer']->getId() === $parentId,
            'project' => $i['subscription']->getId() === $parentId,
            'environment' => $i['project']->getId() === $parentId,
            'service' => $i['env']->getId() === $parentId,
            default => false,
        };
    }

    private function emptyRowAllowed(string $level, ?string $parentId, Project|Subscription $entity): bool
    {
        if ($parentId === null) {
            return true;
        }

        return $level === 'project' ? $entity->getSubscription()->getId() === $parentId : $entity->getCustomer()->getId() === $parentId;
    }

    /**
     * @param array<string, mixed> $i
     *
     * @return list<string> labels above the row (customer, subscription, project, environment), cut at the row's own level
     */
    private function context(array $i, ?string $level = null): array
    {
        $chain = ['customer' => $i['customer']->getName(), 'subscription' => $i['subscription']->getName(), 'project' => $i['project']->getName(), 'environment' => $i['env']->getName()];
        if ($level === null) {
            return array_values($chain);
        }

        return array_values(array_slice($chain, 0, (int) array_search($level, array_keys($chain), true)));
    }

    /** @return list<string> */
    private function contextOf(Project|Subscription $entity): array
    {
        return $entity instanceof Project ? [$entity->getSubscription()->getCustomer()->getName(), $entity->getSubscription()->getName()] : [$entity->getCustomer()->getName()];
    }

    /**
     * @return array<string, float>
     */
    private function limits(object $entity): array
    {
        $sum = static function (array $all): array {
            $out = ['cpu' => 0.0, 'memory' => 0.0, 'disk' => 0.0];
            foreach ($all as $l) {
                $out['cpu'] += (float) $l['cpu'] * 100;
                $out['memory'] += (float) $l['memoryMB'] * self::MB;
                $out['disk'] += (float) $l['diskGB'] * self::GB;
            }

            return $out;
        };

        return match (true) {
            $entity instanceof Environment => $sum([$entity->cellLimits()]),
            $entity instanceof Project => $sum([$entity->effectiveLimits()]),
            $entity instanceof Subscription => $sum([$entity->effectiveLimits()]),
            $entity instanceof Customer => $sum(array_map(static fn (Subscription $s) => $s->effectiveLimits(), $this->em->getRepository(Subscription::class)->findBy(['customer' => $entity]))),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $c
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed> `MonitoringRow`
     */
    private function row(array $c, string $level, int $from, int $now, array $server): array
    {
        /** @var MetricTarget $target */
        $target = $c['target'];
        $metrics = ['cpu', 'memory', 'disk', 'net_in', 'net_out', 'requests'];
        $perService = $level === 'service';
        $result = [];
        foreach ($metrics as $metric) {
            if ($target->targets === [] || ($perService && !in_array($metric, ['cpu', 'memory', 'requests'], true))) {
                $result[$metric] = null;
                continue;
            }
            $series = $this->query->series($target, [$metric], $from, $now, 30, $now)['series'][0];
            $current = $series['summary']['current'];
            $limit = $target->limits[$metric] ?? null;
            $serverLimit = $server['limits'][$metric] ?? null;
            if ($current === null && $series['points'] === []) {
                $result[$metric] = $metric === 'requests' ? null : ['current' => null, 'avg' => null, 'max' => null, 'limit' => $limit, 'pct' => null, 'pctOfServer' => null, 'sparkline' => []];
                continue;
            }
            $result[$metric] = [
                'current' => $current,
                'avg' => $series['summary']['avg'],
                'max' => $series['summary']['max'],
                'limit' => $limit,
                'pct' => $current !== null && $limit !== null && $limit > 0 ? round($current / $limit * 100, 1) : null,
                'pctOfServer' => $current !== null && $serverLimit !== null && $serverLimit > 0 ? round($current / $serverLimit * 100, 1) : null,
                'sparkline' => array_map(static fn (array $p) => $p[1], $series['points']),
            ];
        }

        return [
            'level' => $level,
            'id' => $c['id'],
            'label' => $c['label'],
            'context' => $c['context'],
            'pendingDeletion' => $c['pending'],
            'pendingEnvironments' => $c['pendingEnvironments'],
            'environments' => $c['environments'],
            'drillable' => $level !== 'service',
            'metrics' => $result,
        ];
    }

    /**
     * Sum of the shown live rows per metric: what the rows explain of the server (the rest is the platform itself).
     *
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, float|null>
     */
    private function totals(array $items): array
    {
        $out = [];
        foreach (self::SORTS as $metric) {
            $values = array_filter(array_map(static fn (array $r) => $r['metrics'][$metric]['current'] ?? null, $items), static fn ($v) => $v !== null);
            $out[$metric] = $values === [] ? null : array_sum($values);
        }

        return $out;
    }

    /**
     * Whole server: limits (cores, RAM, disk of all nodes) and the newest value of each metric summed over the nodes.
     *
     * @return array{limits: array<string, float>, out: array<string, mixed>}
     */
    private function server(int $now): array
    {
        $limits = ['cpu' => 0.0, 'memory' => 0.0, 'disk' => 0.0];
        $ids = [];
        foreach ($this->em->getRepository(Node::class)->findBy([], ['name' => 'ASC']) as $node) {
            $target = $this->scopes->resolve('node', $node->getId());
            $ids[] = $node->getId();
            foreach ($limits as $k => $_) {
                $limits[$k] += $target->limits[$k] ?? 0.0;
            }
        }
        $all = new MetricTarget('node', 'all', 'all', 'node', $ids);
        $metrics = [];
        foreach (['cpu', 'memory', 'disk', 'net_in', 'net_out'] as $metric) {
            $latest = $this->query->latest($all, $metric, $now);
            $metrics[$metric] = ['current' => $latest[1] ?? null, 'limit' => ($limits[$metric] ?? 0.0) > 0 ? $limits[$metric] : null];
        }

        return ['limits' => array_filter($limits, static fn (float $v) => $v > 0), 'out' => ['nodes' => count($ids), 'metrics' => $metrics]];
    }

    /** @return array{level: string, id: string, label: string}|null */
    private function parent(string $level, string $id): array
    {
        $parentLevel = self::LEVELS[array_search($level, self::LEVELS, true) - 1];
        $class = ['customer' => Customer::class, 'subscription' => Subscription::class, 'project' => Project::class, 'environment' => Environment::class][$parentLevel];
        $entity = $this->em->find($class, $id) ?? throw ProblemException::notFound($parentLevel.'.not_found');

        return ['level' => $parentLevel, 'id' => $id, 'label' => $entity->getName()];
    }
}
