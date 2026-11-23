<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\AlertRule;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tag `Monitoring`: alert rules on metrics, events and monitors. Customers see and change rules of their own subscriptions only; platform rules are for operators. */
final class AlertController extends ApiController
{
    private const SORTABLE = ['name' => 'a.name', 'createdAt' => 'a.createdAt', 'lastFiredAt' => 'a.lastFiredAt'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AlertRules $rules,
        private readonly AlertEvaluator $evaluator,
        private readonly AlertNotifier $notifier,
        private readonly Visible $visible,
    ) {
    }

    #[Op('GET', '/alert-rules', 'listAlertRules', 'alert.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('a')->from(AlertRule::class, 'a'), 'a', $user, false);
        Filters::apply($qb, $request, ['subscriptionId' => 'a.subscriptionId']);
        if (is_string($type = $request->query->get('scopeType')) && $type !== '') {
            // the scope lives in the JSON condition: filter after loading (rule counts are small)
            $all = array_values(array_filter($qb->getQuery()->getResult(), static fn (AlertRule $r) => ($r->getCondition()['scope']['type'] ?? $r->getCondition()['kind']) === $type));
            $all = $this->filtered($all, $request);

            return $this->json($this->inMemory($request, $all));
        }
        if (is_string($enabled = $request->query->get('enabled')) && $enabled !== '') {
            in_array($enabled, ['true', 'false', '1', '0'], true) || throw ProblemException::invalid('enabled', 'boolean');
            $qb->andWhere('a.enabled = :enabled')->setParameter('enabled', in_array($enabled, ['true', '1'], true));
        }
        if (is_string($state = $request->query->get('state')) && $state !== '') {
            in_array($state, ['ok', 'firing', 'muted'], true) || throw ProblemException::invalid('state', 'one of: ok, firing, muted');
            $state === 'muted' ? $qb->andWhere('a.enabled = :on')->setParameter('on', false) : $qb->andWhere('a.enabled = :on AND a.state = :state')->setParameter('on', true)->setParameter('state', $state);
        }

        return $this->json(Page::from($request)->query($qb, 'a', ['a.name'], self::SORTABLE, 'name', static fn (AlertRule $r) => $r->toArray()));
    }

    #[Op('POST', '/alert-rules', 'createAlertRule', 'alert.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->rules->create(Body::from($request), $user)->toArray(), 201);
    }

    #[Op('GET', '/alert-rules/{alertRuleId}', 'getAlertRule', 'alert.read')]
    public function show(string $alertRuleId): JsonResponse
    {
        return $this->json($this->rules->find($alertRuleId, 'alert.read')->toArray());
    }

    #[Op('PATCH', '/alert-rules/{alertRuleId}', 'updateAlertRule', 'alert.manage')]
    public function update(string $alertRuleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->rules->update($this->rules->find($alertRuleId, 'alert.manage'), Body::from($request), $user)->toArray());
    }

    #[Op('DELETE', '/alert-rules/{alertRuleId}', 'deleteAlertRule', 'alert.manage')]
    public function delete(string $alertRuleId, #[CurrentUser] User $user): JsonResponse
    {
        $this->rules->delete($this->rules->find($alertRuleId, 'alert.manage'), $user);

        return new JsonResponse(null, 204);
    }

    /** A test message through every channel (marked `test: true`), no incident, no `alert.fired`; says whether the condition holds now. */
    #[Op('POST', '/alert-rules/{alertRuleId}/test', 'testAlertRule', 'alert.manage')]
    public function test(string $alertRuleId): JsonResponse
    {
        $rule = $this->rules->find($alertRuleId, 'alert.manage');
        $now = time();
        $breach = $this->evaluator->breach($rule, $now);
        $sent = $this->notifier->notify($rule, 'alert.fired', $this->evaluator->params($rule, $breach), [], new \DateTimeImmutable('@'.$now), true);

        return $this->json(['sent' => $sent['sent'], 'wouldFire' => $breach['met'], 'currentValue' => $breach['value'], 'failed' => $sent['failed']]);
    }

    /**
     * @param list<AlertRule> $rules
     *
     * @return list<AlertRule>
     */
    private function filtered(array $rules, Request $request): array
    {
        $enabled = $request->query->get('enabled');
        $state = $request->query->get('state');

        return array_values(array_filter($rules, static fn (AlertRule $r) => (!is_string($enabled) || $enabled === '' || $r->isEnabled() === in_array($enabled, ['true', '1'], true))
            && (!is_string($state) || $state === '' || $r->toArray()['state'] === $state)));
    }

    /**
     * @param list<AlertRule> $rules
     *
     * @return array{items: list<mixed>, total: int, page: int, perPage: int}
     */
    private function inMemory(Request $request, array $rules): array
    {
        $page = Page::from($request);
        $sort = $page->sortField(array_keys(self::SORTABLE), 'name');
        $field = ltrim($sort, '-');
        $value = static fn (AlertRule $r) => match ($field) { 'createdAt' => $r->getCreatedAt()->getTimestamp(), 'lastFiredAt' => $r->getLastFiredAt()?->getTimestamp() ?? 0, default => mb_strtolower($r->getName()) };
        usort($rules, static fn (AlertRule $a, AlertRule $b) => ($value($a) <=> $value($b)) * (str_starts_with($sort, '-') ? -1 : 1));

        return $page->slice(array_map(static fn (AlertRule $r) => $r->toArray(), $rules), static fn (array $r) => $r['name']);
    }
}
