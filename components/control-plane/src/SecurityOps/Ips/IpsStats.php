<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Api\ProblemException;
use App\Entity\IpsDecision;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/** Numbers only: new bans per origin, top scenarios, timeline, active bans. */
final readonly class IpsStats
{
    private const RANGES = ['24h' => 24, '7d' => 168, '30d' => 720];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return array<string, mixed> `IpsStats` */
    public function get(Request $request, ?\DateTimeImmutable $now = null): array
    {
        $range = (string) $request->query->get('range', '24h');
        $hours = self::RANGES[$range] ?? throw ProblemException::invalid('range', 'one of: '.implode(', ', array_keys(self::RANGES)));
        $now ??= new \DateTimeImmutable();
        $step = $hours <= 24 ? 3600 : 86400;
        $buckets = intdiv($hours * 3600, $step);
        $start = (intdiv($now->getTimestamp(), $step) + 1) * $step - $buckets * $step;
        $qb = $this->em->createQueryBuilder()->select('d.origin', 'd.scenario', 'd.createdAt')->from(IpsDecision::class, 'd')->where('d.createdAt >= :s')->setParameter('s', (new \DateTimeImmutable())->setTimestamp($start));
        is_string($node = $request->query->get('nodeId')) && $node !== '' && $qb->andWhere('d.nodeId = :n')->setParameter('n', $node);
        $new = ['local' => 0, 'community' => 0, 'manual' => 0, 'console' => 0];
        $scenarios = [];
        $line = [];
        for ($i = 0; $i < $buckets; ++$i) {
            $line[$i] = ['t' => gmdate('Y-m-d\TH:i:s\Z', $start + $i * $step), 'bans' => 0];
        }
        foreach ($qb->getQuery()->getResult() as $row) {
            ++$new[$row['origin']];
            $row['scenario'] === null || $scenarios[$row['scenario']] = ($scenarios[$row['scenario']] ?? 0) + 1;
            $i = intdiv($row['createdAt']->getTimestamp() - $start, $step);
            isset($line[$i]) && ++$line[$i]['bans'];
        }
        arsort($scenarios);
        $top = array_slice($scenarios, 0, 5, true);

        return [
            'range' => $range,
            'newBans' => $new,
            'activeBans' => (int) $this->em->createQuery('SELECT COUNT(d.id) FROM '.IpsDecision::class.' d WHERE d.active = true AND d.expiresAt > :n')->setParameter('n', $now)->getSingleScalarResult(),
            'topScenarios' => array_map(static fn (string $s, int $n) => ['scenario' => $s, 'count' => $n], array_keys($top), $top),
            'timeline' => $line,
        ];
    }
}
