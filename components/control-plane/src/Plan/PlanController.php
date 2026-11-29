<?php

declare(strict_types=1);

namespace App\Plan;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Isolation;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Plan\Access as AccessSwitches;
use App\Job\JobQueue;
use App\Security\Access;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Service plans: templates for limits and isolation. Operators manage them; customers see self-service plans and their own. */
final class PlanController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Access $access, private readonly Usage $usage, private readonly JobQueue $jobs, private readonly \App\System\SingleOwner $singleOwner)
    {
    }

    #[Op('GET', '/plans', 'listPlans', 'serviceplan.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('p')->from(ServicePlan::class, 'p');
        if (!$user->isOperator()) {
            $grants = $user->grants();
            $qb->where('p.selfService = true OR p.id IN (SELECT IDENTITY(s.plan) FROM '.Subscription::class.' s WHERE IDENTITY(s.customer) IN (:vc) OR s.id IN (:vs))')
                ->setParameter('vc', array_keys($grants->customers) ?: [''])->setParameter('vs', array_keys($grants->subscriptions) ?: ['']);
        }

        return $this->json(Page::from($request)->query($qb, 'p', ['p.name', 'p.description'], ['name' => 'p.name', 'createdAt' => 'p.createdAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/plans', 'createPlan', 'serviceplan.manage')]
    public function create(Request $request): JsonResponse
    {
        $this->singleOwner->forbidWhenOn('serviceplan.create');
        $plan = new ServicePlan('x', [], Isolation::Standard);
        $this->fill($plan, Body::from($request));
        $this->em->persist($plan);
        $this->em->flush();

        return $this->json($this->view($plan), 201);
    }

    #[Op('GET', '/plans/{planId}', 'getPlan', 'serviceplan.read')]
    public function show(string $planId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->view($this->visible($planId, $user)));
    }

    #[Op('PUT', '/plans/{planId}', 'updatePlan', 'serviceplan.manage')]
    public function update(string $planId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $plan = $this->access->load(ServicePlan::class, $planId);
        $subscriptions = $this->em->getRepository(Subscription::class)->findBy(['plan' => $plan]);
        $before = array_map(static fn (Subscription $s) => $s->effectiveAccess(), $subscriptions);
        $this->fill($plan, Body::from($request));
        $this->em->flush();
        // ADR-0024: a plan that no longer allows external database access closes the open ports of the subscriptions that followed it
        foreach ($subscriptions as $i => $subscription) {
            $now = $subscription->effectiveAccess();
            if (($before[$i]['externalDatabase'] && !$now['externalDatabase']) || ($before[$i]['externalDatabaseAny'] && !$now['externalDatabaseAny'])) {
                $this->jobs->enqueue('subscription.close_external_databases', $user, $subscription->getName(), ['subscriptionId' => $subscription->getId()], $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);
            }
        }
        // A lowered limit does not remove anything, it is reported
        foreach ($this->em->getRepository(Subscription::class)->findBy(['plan' => $plan]) as $subscription) {
            foreach ($this->usage->exceeded($subscription) as $over) {
                $this->usage->announce($subscription, $over['limit'], $over['used'], $over['max']);
            }
        }

        return $this->json($this->view($plan));
    }

    #[Op('DELETE', '/plans/{planId}', 'deletePlan', 'serviceplan.manage')]
    public function delete(string $planId): Response
    {
        $plan = $this->access->load(ServicePlan::class, $planId);
        $this->em->getRepository(Subscription::class)->count(['plan' => $plan]) > 0 && throw ProblemException::conflict('serviceplan.in_use');
        $this->em->remove($plan);
        $this->em->flush();

        return new Response(status: 204);
    }

    private function visible(string $planId, User $user): ServicePlan
    {
        $plan = $this->em->find(ServicePlan::class, $planId);
        $grants = $user->grants();
        $allowed = $plan !== null && ($user->isOperator() || $plan->isSelfService() || $this->em->createQueryBuilder()->select('COUNT(s.id)')->from(Subscription::class, 's')
            ->where('s.plan = :p AND (IDENTITY(s.customer) IN (:vc) OR s.id IN (:vs))')->setParameter('p', $plan)
            ->setParameter('vc', array_keys($grants->customers) ?: [''])->setParameter('vs', array_keys($grants->subscriptions) ?: [''])
            ->getQuery()->getSingleScalarResult() > 0);

        return $allowed ? $plan : throw ProblemException::notFound('serviceplan.not_found');
    }

    private function fill(ServicePlan $plan, Body $body): void
    {
        $name = $body->string('name', 2, 60);
        $other = $this->em->getRepository(ServicePlan::class)->findOneBy(['name' => $name]);
        $other !== null && $other->getId() !== $plan->getId() && throw ProblemException::conflict('serviceplan.exists');
        $securityTier = $body->optionalString('securityTier') ?? 'standard';
        in_array($securityTier, ['standard', 'professional', 'enterprise'], true) || throw ProblemException::invalid('securityTier', 'standard, professional or enterprise');
        $plan->replace(
            $name,
            Limits::parse($body->object('limits')),
            $body->optionalEnum('isolation', Isolation::class) ?? Isolation::Standard,
            $body->optionalBool('selfService') ?? false,
            $body->optionalString('description', 0, 500),
            $body->optionalObject('ai'),
            $securityTier,
        );
        $plan->setAccess(AccessSwitches::parse($body->optionalObject('access')));
    }

    /** @return array<string, mixed> */
    private function view(ServicePlan $plan): array
    {
        return $plan->toArray($this->em->getRepository(Subscription::class)->count(['plan' => $plan]));
    }
}
