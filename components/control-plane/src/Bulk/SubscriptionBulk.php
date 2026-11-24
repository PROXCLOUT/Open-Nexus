<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Job;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Access;
use App\Security\Visibility;
use App\Software\UpdatePolicies;
use App\Subscription\SubscriptionController;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/** `POST /bulk/subscriptions`: every action runs the single action of `SubscriptionController` (plan for the dry run, confirmation for the real run). */
final class SubscriptionBulk extends AbstractBulkHandler
{
    private const ACTIONS = ['change_plan' => 'subscription.limits', 'suspend' => 'subscription.suspend', 'resume' => 'subscription.suspend', 'set_limit_overrides' => 'subscription.limits', 'set_update_policy' => 'software.policy.manage'];

    public function __construct(
        EntityManagerInterface $em,
        BulkCall $call,
        private readonly SubscriptionController $subscriptions,
        private readonly UpdatePolicies $policies,
        private readonly Access $access,
        private readonly Audit $audit,
    ) {
        parent::__construct($em, $call);
    }

    public function resource(): string
    {
        return 'subscriptions';
    }

    public function actions(): array
    {
        return self::ACTIONS;
    }

    protected function params(): array
    {
        return ['change_plan' => ['planId'], 'set_limit_overrides' => ['overrides'], 'set_update_policy' => ['policy']];
    }

    public function validate(string $action, array $params): array
    {
        $params = parent::validate($action, $params);
        isset($params['planId']) && (!is_string($params['planId']) || $this->em->find(ServicePlan::class, $params['planId']) === null) && throw ProblemException::notFound('serviceplan.not_found');
        isset($params['overrides']) && !is_array($params['overrides']) && throw ProblemException::invalid('overrides', 'object');
        isset($params['policy']) && !is_array($params['policy']) && throw ProblemException::invalid('policy', 'object');

        return $params;
    }

    public function resolve(User $user, array $filter): array
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's'), 's', $user);
        foreach (['customerId' => 'IDENTITY(s.customer)', 'planId' => 'IDENTITY(s.plan)', 'status' => 's.status'] as $name => $field) {
            ($v = self::text($filter, $name)) !== null && $qb->andWhere("{$field} = :{$name}")->setParameter($name, $v);
        }
        ($q = self::text($filter, 'q')) !== null && $qb->andWhere('LOWER(s.name) LIKE :q')->setParameter('q', '%'.addcslashes(mb_strtolower($q), '%_\\').'%');

        return $this->ids($qb->orderBy('s.name'), 's');
    }

    public function inspect(User $user, string $action, string $id, array $params, Request $base): array
    {
        $subscription = $this->em->find(Subscription::class, $id) ?? throw ProblemException::notFound('subscription.not_found');
        $cap = self::ACTIONS[$action];
        if ($action === 'set_update_policy') {
            $this->access->load(Subscription::class, $id, $cap);
            $this->policies->save($subscription, $params['policy'], false); // validates against the ceiling, writes nothing

            return ['name' => $subscription->getName(), 'preview' => ['auto' => $params['policy']['auto'] ?? null]];
        }
        $response = $this->call->run($base, $cap, $this->body($action, $params, false), fn (Request $r) => match ($action) {
            'change_plan' => $this->subscriptions->changePlan($id, $r, $user),
            'suspend' => $this->subscriptions->suspend($id, $r, $user),
            'resume' => $this->subscriptions->resume($id, $r, $user),
            default => $this->subscriptions->setOverrides($id, $r, $user),
        });
        $preview = $action === 'change_plan' ? ['from' => $subscription->getPlan()->getName(), 'to' => $this->em->find(ServicePlan::class, $params['planId'])?->getName()] : [];
        $same = $action === 'change_plan' && $subscription->getPlan()->getId() === $params['planId'];
        $same && throw ProblemException::conflict('bulk.no_change');

        $planned = $this->planned($response);

        return ['name' => $subscription->getName(), 'preview' => $preview + $planned['preview'], 'warnings' => $planned['warnings']];
    }

    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job
    {
        if ($action === 'set_update_policy') {
            $subscription = $this->access->load(Subscription::class, $id, self::ACTIONS[$action]);
            $this->policies->save($subscription, $params['policy']);
            $this->audit->record($user->getEmail(), 'software.policy.changed', $subscription->getName(), ['auto' => $params['policy']['auto'] ?? null, 'bulk' => true], $subscription);

            return null;
        }
        $response = $this->call->run($base, self::ACTIONS[$action], $this->body($action, $params, true), fn (Request $r) => match ($action) {
            'change_plan' => $this->subscriptions->changePlan($id, $r, $user),
            'suspend' => $this->subscriptions->suspend($id, $r, $user),
            'resume' => $this->subscriptions->resume($id, $r, $user),
            default => $this->subscriptions->setOverrides($id, $r, $user),
        });

        return $this->jobOf($response);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    private function body(string $action, array $params, bool $confirm): array
    {
        return $params + ['confirm' => $confirm];
    }
}
