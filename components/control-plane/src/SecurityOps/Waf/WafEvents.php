<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\Filters;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\WafEvent;
use App\Entity\Wire;
use App\Monitoring\Visible;
use App\Security\Access;
use App\SecurityOps\Cidr;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/** Hits of the WAF: restricted list (visitor addresses masked for customers), summary for the card „Geschützt“. Never header, cookie or body. */
final readonly class WafEvents
{
    private const RANGES = ['24h' => 24, '7d' => 168, '30d' => 720];

    public function __construct(private EntityManagerInterface $em, private Visible $visible, private Access $access, private WafSites $sites, private WafSettings $settings)
    {
    }

    /** The events of the request's filters, restricted to what the user may see; a foreign domain answers 404. */
    public function query(Request $request, User $user): QueryBuilder
    {
        if (is_string($domainId = $request->query->get('domainId')) && $domainId !== '') {
            $this->access->load(Domain::class, $domainId, 'waf.read');
        }
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('e')->from(WafEvent::class, 'e'), 'e', $user);
        Filters::apply($qb, $request, ['domainId' => 'e.domainId', 'environmentId' => 'e.environmentId', 'subscriptionId' => 'e.subscriptionId', 'action' => 'e.action']);
        foreach (['from' => 'e.ts >= :from', 'to' => 'e.ts <= :to'] as $param => $clause) {
            if (is_string($raw = $request->query->get($param)) && $raw !== '') {
                $time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $raw) ?: throw ProblemException::invalid($param, 'date-time');
                $qb->andWhere($clause)->setParameter($param, $time->getTimestamp());
            }
        }
        if (is_string($rule = $request->query->get('ruleId')) && $rule !== '') {
            ctype_digit($rule) || throw ProblemException::invalid('ruleId', 'integer');
            $qb->andWhere('e.ruleId = :rule')->setParameter('rule', (int) $rule);
        }

        return $qb;
    }

    /** @return array{items: list<mixed>, total: int, page: int, perPage: int} */
    public function list(Request $request, User $user, bool $unmasked): array
    {
        return Page::from($request)->query($this->query($request, $user), 'e', ['e.uri', 'e.messageKey'], ['time' => 'e.ts'], '-time', fn (WafEvent $e) => $this->view($e, $unmasked));
    }

    /** @return array<string, mixed> `WafEvent` */
    public function view(WafEvent $e, bool $unmasked): array
    {
        return [
            'id' => $e->id,
            'time' => gmdate('Y-m-d\TH:i:s\Z', $e->ts),
            'ruleId' => $e->ruleId,
            'messageKey' => $e->messageKey,
            'severity' => $e->severity,
            'action' => $e->action,
            'uri' => $e->uri,
            'method' => $e->method,
            'status' => $e->status,
            'ip' => $unmasked ? $e->ip : Cidr::masked($e->ip),
            'ipMasked' => !$unmasked,
            'country' => $e->country,
            'domainId' => $e->domainId,
            'environmentId' => $e->environmentId,
            'subscriptionId' => $e->subscriptionId,
        ];
    }

    /**
     * @return array<string, mixed> `WafSummary`
     *
     * @throws ProblemException 422
     */
    public function summary(Request $request, User $user, bool $withRules, ?\DateTimeImmutable $now = null): array
    {
        $range = (string) $request->query->get('range', '24h');
        $hours = self::RANGES[$range] ?? throw ProblemException::invalid('range', 'one of: '.implode(', ', array_keys(self::RANGES)));
        $now ??= new \DateTimeImmutable();
        $step = $hours <= 24 ? 3600 : 86400;
        $buckets = intdiv($hours * 3600, $step);
        $end = (intdiv($now->getTimestamp(), $step) + 1) * $step;
        $start = $end - $buckets * $step;
        $rows = $this->query($request, $user)->select('e.ts', 'e.action', 'e.ruleId', 'e.category')->andWhere('e.ts >= :start')->setParameter('start', $start)->getQuery()->getArrayResult();

        $line = [];
        for ($i = 0; $i < $buckets; ++$i) {
            $line[$i] = ['t' => gmdate('Y-m-d\TH:i:s\Z', $start + $i * $step), 'blocked' => 0, 'detected' => 0];
        }
        $totals = ['blocked' => 0, 'detected' => 0, 'allowed_by_exclusion' => 0];
        $rules = [];
        $categories = [];
        foreach ($rows as $row) {
            $totals[$row['action']] = ($totals[$row['action']] ?? 0) + 1;
            $i = intdiv($row['ts'] - $start, $step);
            if (isset($line[$i]) && isset($line[$i][$row['action'] === 'blocked' ? 'blocked' : 'detected']) && $row['action'] !== 'allowed_by_exclusion') {
                ++$line[$i][$row['action'] === 'blocked' ? 'blocked' : 'detected'];
            }
            if ($row['action'] !== 'allowed_by_exclusion') {
                $rules[$row['ruleId']] = ($rules[$row['ruleId']] ?? 0) + 1;
                $categories[$row['category']] = ($categories[$row['category']] ?? 0) + 1;
            }
        }
        arsort($rules);
        arsort($categories);
        $domainId = $request->query->get('domainId');
        $mode = is_string($domainId) && $domainId !== '' ? $this->sites->effective($this->access->load(Domain::class, $domainId, 'waf.read'))['mode'] : (string) $this->settings->section()->raw('defaultMode');
        $state = ['block' => 'protected', 'detect' => 'detect_only', 'off' => 'off'][$mode];

        return [
            'range' => $range,
            'blocked' => $totals['blocked'],
            'detected' => $totals['detected'],
            'allowedByExclusion' => $totals['allowed_by_exclusion'],
            'topCategories' => array_map(static fn (string $c, int $n) => ['category' => $c, 'labelKey' => 'waf.category.'.$c, 'count' => $n], array_keys(array_slice($categories, 0, 5, true)), array_slice($categories, 0, 5, true)),
            'topRules' => $withRules ? array_map(static fn (int $id, int $n) => ['ruleId' => $id, 'count' => $n], array_keys(array_slice($rules, 0, 5, true)), array_slice($rules, 0, 5, true)) : [],
            'timeline' => array_values($line),
            'card' => ['state' => $state, 'blocked' => $totals['blocked'], 'windowHours' => $hours, 'simpleKey' => 'waf.card.'.$state],
        ];
    }

    /** Message key shown for a rule */
    public static function messageKey(int $ruleId): string
    {
        return "waf.rule.{$ruleId}.title";
    }

    public static function newId(): string
    {
        return Wire::id();
    }
}
