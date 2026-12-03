<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Isolation;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Audit\Audit;
use App\Capacity\Capacity;
use App\Plan\Access as AccessSwitches;
use App\Plan\Limits;
use App\Auth\Approvals;
use App\Project\PurgeNowPlan;
use App\Security\Access;
use App\Security\PurgeNow;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SubscriptionController extends ApiController
{
    /** Capability families shown in `permissions` of a subscription */
    public const PERMISSION_PREFIXES = ['subscription.', 'project.', 'extension.', 'service.', 'domain.', 'backup.', 'automation.', 'webhook.', 'help.', 'ai.'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Subscriptions $subscriptions,
        private readonly Usage $usage,
        private readonly Capacity $capacity,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly Approvals $approvals,
        private readonly PurgeNowPlan $purgePlan,
        private readonly \App\System\SingleOwner $singleOwner,
    ) {
    }

    #[Op('GET', '/subscriptions', 'listSubscriptions', 'subscription.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's'), 's', $user);
        foreach (['customerId' => 'IDENTITY(s.customer)', 'planId' => 'IDENTITY(s.plan)', 'status' => 's.status'] as $filter => $field) {
            if (is_string($value = $request->query->get($filter))) {
                $qb->andWhere("{$field} = :{$filter}")->setParameter($filter, $value);
            }
        }

        return $this->json(Page::from($request)->query($qb, 's', ['s.name'], ['name' => 's.name', 'createdAt' => 's.createdAt', 'status' => 's.status'], 'name', $this->view(...)));
    }

    #[Op('POST', '/subscriptions', 'createSubscription', 'subscription.create')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('subscription.create');
        $body = Body::from($request);
        $customer = $this->access->load(Customer::class, $body->string('customerId', 1, 26), 'subscription.create');
        $plan = $this->em->find(ServicePlan::class, $body->string('planId', 1, 26));
        if ($plan === null || !$user->operatorCan('serviceplan.manage') && !$plan->isSelfService()) {
            throw ProblemException::notFound('serviceplan.not_found');
        }
        $name = $body->string('name', 2, 60);
        $isolation = $body->optionalEnum('isolation', Isolation::class);

        $initial = $body->optionalObject('initialProject');
        if ($initial !== null) { // validated now, created by the provisioning job
            $parsed = Body::of($initial);
            $parsed->string('name', 2, 60);
            Limits::narrow($plan->getLimits(), Limits::parseOverrides($parsed->optionalObject('limitOverrides') ?? []));
        }

        return $this->accepted($this->subscriptions->create($customer, $plan, $name, $isolation, $initial, $user));
    }

    #[Op('GET', '/subscriptions/{subscriptionId}', 'getSubscription', 'subscription.read')]
    public function show(string $subscriptionId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Subscription::class, $subscriptionId)));
    }

    #[Op('PATCH', '/subscriptions/{subscriptionId}', 'updateSubscription', 'subscription.update')]
    public function update(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $subscription->rename(Body::from($request)->optionalString('name', 2, 60) ?? $subscription->getName());
        $this->em->flush();

        return $this->json($this->view($subscription));
    }

    #[Op('DELETE', '/subscriptions/{subscriptionId}', 'deleteSubscription', 'subscription.delete')]
    public function delete(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $subscription->getStatus() === 'deleting' && throw ProblemException::conflict('subscription.not_ready');

        return $this->planOrJob(
            $request,
            new Plan('subscription.delete', [['plan.delete_subscription', ['name' => $subscription->getName()]], ['plan.mark_deleted', ['purgeAfter' => (new \DateTimeImmutable('+'.Project::GRACE_DAYS.' days'))->format('Y-m-d\TH:i:s\Z')]]], true),
            function () use ($subscription, $user) {
                $subscription->setStatus('deleting');
                $this->em->flush();

                return $this->job('subscription.delete', $user, $subscription);
            },
        );
    }

    /** "Endgültig löschen" (operator, `system.purge`): all projects, their cells and the subscription itself at once; one second signature per cell over `cell.purge_now`. */
    #[Op('POST', '/subscriptions/{subscriptionId}/purge-now', 'purgeSubscriptionNow', PurgeNow::CAPABILITY)]
    public function purgeNow(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $subscription->getStatus() === 'provisioning' && !$this->subscriptions->provisionStuck($subscription) && throw ProblemException::conflict('subscription.not_ready');
        $body = Body::from($request);
        $reason = PurgeNow::reason($body);
        PurgeNow::assertName($body, $subscription->getName());
        $projects = $this->em->getRepository(Project::class)->findBy(['subscription' => $subscription], ['createdAt' => 'ASC', 'id' => 'ASC']);

        return $this->planOrJob(
            $request,
            new Plan('subscription.purge_now', $this->purgePlan->steps($projects, $reason, 'subscription', $subscription->getName()), true),
            function () use ($subscription, $user, $body, $reason, $projects) {
                $cells = array_merge(...array_map(fn (Project $p) => array_map(static fn (\App\Entity\Environment $e) => $e->cellId(), $this->purgePlan->cells($p)), $projects));
                $approvals = $cells === [] ? [] : $this->approvals->forCells($body, $user, $cells, 'cell.purge_now');
                $subscription->setStatus('deleting');
                $this->em->flush();

                return $this->job('subscription.purge_now', $user, $subscription, ['reason' => $reason, 'approvals' => $approvals]);
            },
        );
    }

    /** Restarts a failed or stuck provisioning (the job was lost); the provision action is idempotent. */
    #[Op('POST', '/subscriptions/{subscriptionId}/retry-provision', 'retrySubscriptionProvision', 'subscription.create')]
    public function retryProvision(string $subscriptionId, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);

        return $this->accepted($this->subscriptions->retryProvision($subscription, $user));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/change-plan', 'changeSubscriptionPlan', 'subscription.limits')]
    public function changePlan(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $plan = $this->em->find(ServicePlan::class, Body::from($request)->string('planId', 1, 26)) ?? throw ProblemException::notFound('serviceplan.not_found');
        $this->assertFits($subscription, Limits::effective($plan->getLimits(), $subscription->getLimitOverrides()));
        $changes = $this->capacity->subscriptionChanges($subscription, $plan->getLimits(), null);
        $this->capacity->assertRoom($changes);

        return $this->planOrJob(
            $request,
            new Plan('subscription.change_plan', [['plan.change_plan', ['name' => $subscription->getName(), 'from' => $subscription->getPlan()->getName(), 'to' => $plan->getName()]], 'plan.cell_restart', ...$this->capacity->planSteps($changes)]),
            fn () => $this->job('subscription.change_plan', $user, $subscription, ['planId' => $plan->getId()]),
        );
    }

    #[Op('PUT', '/subscriptions/{subscriptionId}/limit-overrides', 'setSubscriptionLimitOverrides', 'subscription.limits')]
    public function setOverrides(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $overrides = Limits::parseOverrides(Body::from($request)->object('overrides'));
        $this->assertFits($subscription, Limits::effective($subscription->getPlan()->getLimits(), $overrides));
        $changes = $this->capacity->subscriptionChanges($subscription, null, $overrides);
        $this->capacity->assertRoom($changes);

        return $this->planOrJob(
            $request,
            new Plan('subscription.apply_limits', [['plan.apply_limits', ['name' => $subscription->getName()]], 'plan.cell_restart', ...$this->capacity->planSteps($changes)]),
            fn () => $this->job('subscription.apply_limits', $user, $subscription, ['overrides' => $overrides]),
        );
    }

    #[Op('PUT', '/subscriptions/{subscriptionId}/access-overrides', 'setSubscriptionAccessOverrides', 'subscription.limits')]
    public function setAccessOverrides(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $before = $subscription->effectiveAccess();
        $subscription->setAccessOverrides(AccessSwitches::parseOverrides(Body::from($request)->object('overrides')));
        $this->em->flush();
        $after = $subscription->effectiveAccess();
        $changed = array_keys(array_filter($after, static fn (bool $on, string $key) => ($before[$key] ?? null) !== $on, ARRAY_FILTER_USE_BOTH));
        $changed === [] || $this->audit->record($user->getEmail(), 'subscription.access_overrides.set', $subscription->getName(), ['changed' => $changed, 'externalDatabase' => $after['externalDatabase'], 'externalDatabaseAny' => $after['externalDatabaseAny']], $subscription);
        // ADR-0024: taking the external database access away closes every open port of the subscription (job, audited)
        if (($before['externalDatabase'] && !$after['externalDatabase']) || ($before['externalDatabaseAny'] && !$after['externalDatabaseAny'])) {
            $this->job('subscription.close_external_databases', $user, $subscription);
        }

        return $this->json($this->view($subscription));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/suspend', 'suspendSubscription', 'subscription.suspend')]
    public function suspend(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $subscription->isSuspended() && throw ProblemException::conflict('subscription.suspended');
        $subscription->isActive() || throw ProblemException::conflict('subscription.not_ready');

        return $this->planOrJob(
            $request,
            new Plan('subscription.suspend', [['plan.suspend_subscription', ['name' => $subscription->getName()]], ['plan.stop_all_services', ['count' => $this->serviceCount($subscription)]]]),
            fn () => $this->job('subscription.suspend', $user, $subscription),
        );
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/resume', 'resumeSubscription', 'subscription.suspend')]
    public function resume(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $subscription->getCustomer()->isSuspended() && throw ProblemException::conflict('customer.suspended');
        $subscription->isSuspended() || throw ProblemException::conflict('subscription.not_ready');

        return $this->planOrJob(
            $request,
            new Plan('subscription.resume', [['plan.resume_subscription', ['name' => $subscription->getName()]]]),
            fn () => $this->job('subscription.resume', $user, $subscription),
        );
    }

    /** @return array<string, mixed> */
    private function view(Subscription $subscription): array
    {
        return $subscription->toArray($this->usage->forApi($subscription), $this->access->permissions($subscription, self::PERMISSION_PREFIXES), $this->em->getRepository(Project::class)->count(['subscription' => $subscription]))
            + ['canRetryProvision' => $this->subscriptions->canRetryProvision($subscription), 'provisionStuck' => $this->subscriptions->provisionStuck($subscription)];
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, Subscription $subscription, array $payload = []): Job
    {
        return $this->jobs->enqueue($type, $user, $subscription->getName(), ['subscriptionId' => $subscription->getId()] + $payload, $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);
    }

    /** @param array<string, int|float> $limits @throws ProblemException 409 subscription.limits_below_usage */
    private function assertFits(Subscription $subscription, array $limits): void
    {
        $counts = $this->usage->counts($subscription);
        foreach (['services' => 'maxServices', 'domains' => 'maxDomains', 'databases' => 'maxDatabases'] as $resource => $limit) {
            $counts[$resource] > $limits[$limit] && throw ProblemException::conflict('subscription.limits_below_usage', ['resource' => $resource]);
        }
    }

    private function serviceCount(Subscription $subscription): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(s.id) FROM '.Service::class.' s JOIN s.environment e JOIN e.project p WHERE p.subscription = :sub')->setParameter('sub', $subscription)->getSingleScalarResult();
    }
}
