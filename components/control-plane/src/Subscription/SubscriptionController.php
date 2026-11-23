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
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Node\Nodes;
use App\Plan\Limits;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SubscriptionController extends ApiController
{
    /** Capability families shown in `permissions` of a subscription */
    public const PERMISSION_PREFIXES = ['subscription.', 'service.', 'domain.', 'backup.', 'automation.', 'webhook.', 'help.', 'ai.'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Subscriptions $subscriptions,
        private readonly Usage $usage,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/subscriptions', 'listSubscriptions', 'subscription.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's'), 's', $user);
        foreach (['customerId' => 'IDENTITY(s.customer)', 'planId' => 'IDENTITY(s.plan)', 'nodeId' => 'IDENTITY(s.node)', 'status' => 's.status'] as $filter => $field) {
            if (is_string($value = $request->query->get($filter))) {
                $qb->andWhere("{$field} = :{$filter}")->setParameter($filter, $value);
            }
        }

        return $this->json(Page::from($request)->query($qb, 's', ['s.name', 's.slug'], ['name' => 's.name', 'createdAt' => 's.createdAt', 'status' => 's.status'], 'name', $this->view(...)));
    }

    #[Op('POST', '/subscriptions', 'createSubscription', 'subscription.create')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $customer = $this->access->load(Customer::class, $body->string('customerId', 1, 26), 'subscription.create');
        $plan = $this->em->find(ServicePlan::class, $body->string('planId', 1, 26));
        if ($plan === null || !$user->isOperator() && !$plan->isSelfService()) {
            throw ProblemException::notFound('serviceplan.not_found');
        }
        $node = null;
        if ($body->has('nodeId')) {
            $this->access->require(null, 'subscription.limits'); // placement is the operator's decision
            $node = $this->em->find(Node::class, $body->string('nodeId', 1, 26)) ?? throw ProblemException::notFound('node.not_found');
        }
        $name = $body->string('name', 2, 60);
        $isolation = $body->optionalEnum('isolation', Isolation::class);

        return $this->accepted($this->subscriptions->create($customer, $plan, $name, $body->optionalString('slug', 2, 41), $node, $isolation, $user));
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
            new Plan('subscription.delete', [['plan.delete_subscription', ['name' => $subscription->getName()]]], true),
            function () use ($subscription, $user) {
                $subscription->setStatus('deleting');
                $this->em->flush();

                return $this->job('subscription.delete', $user, $subscription);
            },
        );
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/change-plan', 'changeSubscriptionPlan', 'subscription.limits')]
    public function changePlan(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $plan = $this->em->find(ServicePlan::class, Body::from($request)->string('planId', 1, 26)) ?? throw ProblemException::notFound('serviceplan.not_found');
        $this->assertFits($subscription, Limits::effective($plan->getLimits(), $subscription->getLimitOverrides()));

        return $this->planOrJob(
            $request,
            new Plan('subscription.change_plan', [['plan.change_plan', ['name' => $subscription->getName(), 'from' => $subscription->getPlan()->getName(), 'to' => $plan->getName()]], 'plan.cell_restart']),
            fn () => $this->job('subscription.change_plan', $user, $subscription, ['planId' => $plan->getId()]),
        );
    }

    #[Op('PUT', '/subscriptions/{subscriptionId}/limit-overrides', 'setSubscriptionLimitOverrides', 'subscription.limits')]
    public function setOverrides(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $overrides = Limits::parseOverrides(Body::from($request)->object('overrides'));
        $this->assertFits($subscription, Limits::effective($subscription->getPlan()->getLimits(), $overrides));

        return $this->planOrJob(
            $request,
            new Plan('subscription.apply_limits', [['plan.apply_limits', ['name' => $subscription->getName()]], 'plan.cell_restart']),
            fn () => $this->job('subscription.apply_limits', $user, $subscription, ['overrides' => $overrides]),
        );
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

    #[Op('POST', '/subscriptions/{subscriptionId}/move', 'moveSubscription', 'subscription.limits')]
    public function move(string $subscriptionId, Request $request, #[CurrentUser] User $user, Nodes $nodes): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $target = $this->em->find(Node::class, Body::from($request)->string('nodeId', 1, 26)) ?? throw ProblemException::notFound('node.not_found');
        $target->getId() === $subscription->getNode()->getId() && throw ProblemException::conflict('subscription.same_node');
        $subscription->isActive() || $subscription->isSuspended() || throw ProblemException::conflict('subscription.not_ready');
        $nodes->assertPlaceable($target);

        return $this->planOrJob(
            $request,
            new Plan('subscription.move', ['plan.backup_before', ['plan.move_subscription', ['name' => $subscription->getName(), 'from' => $subscription->getNode()->getName(), 'to' => $target->getName()]], 'plan.downtime_short']),
            fn () => $this->job('subscription.move', $user, $subscription, ['nodeId' => $target->getId(), 'fromNodeId' => $subscription->getNode()->getId()]),
        );
    }

    /** @return array<string, mixed> */
    private function view(Subscription $subscription): array
    {
        return $subscription->toArray($this->usage->forApi($subscription), $this->access->permissions($subscription, self::PERMISSION_PREFIXES));
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, Subscription $subscription, array $payload = []): Job
    {
        return $this->jobs->enqueue($type, $user, $subscription->getSlug(), ['subscriptionId' => $subscription->getId()] + $payload, $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);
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
        return $this->em->getRepository(Service::class)->count(['subscription' => $subscription]);
    }
}
