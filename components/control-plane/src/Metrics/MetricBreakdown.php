<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Api\ProblemException;
use App\Capacity\CapacitySettings;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;

/** `GET /metrics/breakdown`: one metric over all nodes, subscriptions or services the user may see, largest first (the utilisation page and "top consumers"). */
final readonly class MetricBreakdown
{
    private const MAX_TARGETS = 200;

    public function __construct(private EntityManagerInterface $em, private Access $access, private MetricScopes $scopes, private MetricQuery $query, private CapacitySettings $capacity)
    {
    }

    /**
     * @return array<string, mixed> `MetricBreakdown`
     *
     * @throws ProblemException
     */
    public function run(User $user, string $by, string $metric, string $range, int $limit, int $now): array
    {
        isset(MetricCatalog::METRICS[$metric]) || throw ProblemException::invalid('metric', 'unknown metric');
        MetricCatalog::supports($metric, $by) || throw new ProblemException(422, 'metrics.metric_unsupported', ['metric' => $metric, 'scope' => $by]);
        isset(MetricQuery::RANGES[$range]) || throw ProblemException::invalid('range', 'one of 1h, 24h, 7d, 30d');

        $ids = $this->ids($user, $by);
        $truncated = count($ids) > self::MAX_TARGETS;
        $rows = [];
        [$warn, $critical] = $this->capacity->thresholds($metric);
        foreach (array_slice($ids, 0, self::MAX_TARGETS) as $id) {
            $target = $this->scopes->resolve($by, $id);
            $series = $this->query->series($target, [$metric], $now - MetricQuery::RANGES[$range], $now, 30, $now)['series'][0];
            $limitValue = $target->limits[$metric] ?? null;
            $current = $series['summary']['current'];
            $pct = $current !== null && $limitValue !== null && $limitValue > 0 ? round($current / $limitValue * 100, 1) : null;
            $rows[] = [
                'scope' => $by, 'id' => $id, 'label' => $target->label, 'unit' => $series['unit'],
                'current' => $current, 'avg' => $series['summary']['avg'], 'max' => $series['summary']['max'],
                'limit' => $limitValue, 'pct' => $pct,
                'status' => $pct === null ? ($current === null ? 'unknown' : 'ok') : ($pct >= $critical ? 'critical' : ($pct >= $warn ? 'warning' : 'ok')),
                'sparkline' => array_map(static fn (array $p) => $p[1], $series['points']),
            ];
        }
        usort($rows, static fn (array $a, array $b) => ($b['current'] ?? -1) <=> ($a['current'] ?? -1));

        return ['by' => $by, 'metric' => $metric, 'range' => $range, 'truncated' => $truncated, 'items' => array_slice($rows, 0, $limit)];
    }

    /** @return list<string> */
    private function ids(User $user, string $by): array
    {
        if ($by === 'node') {
            $this->access->require(null, 'system.read');

            return array_map(static fn (Node $n) => $n->getId(), $this->em->getRepository(Node::class)->findBy([], ['name' => 'ASC']));
        }
        if ($by === 'subscription') {
            $qb = $this->em->createQueryBuilder()->select('s.id')->from(Subscription::class, 's')->orderBy('s.name');

            return array_map('strval', Visibility::subscriptions($qb, 's', $user)->getQuery()->getSingleColumnResult());
        }
        $qb = $this->em->createQueryBuilder()->select('sv.id')->from(Service::class, 'sv')->join('sv.environment', 'vis_e')->orderBy('sv.name');
        Visibility::environments($qb, 'vis_e', $user);

        return array_map('strval', $qb->getQuery()->getSingleColumnResult());
    }
}
