<?php

declare(strict_types=1);

namespace App\Support;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Security\Access;
use App\Security\BearerTokenAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * "View as customer" (contracts/support-access.md): a time-limited, visible session as a customer user. The token belongs to the imitated session: its
 * rights are exactly those of the target user (see `BearerTokenAuthenticator`, `SecurityGate`), `view` reads only, `act` writes within the target's rights
 * and the fixed deny-list; every request of an `act` session is audited with the operator as actor and the target as `on_behalf_of`.
 */
final class ImpersonationController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly ImpersonationSettings $settings,
        private readonly SupportAccessService $service,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    #[Op('GET', '/impersonations', 'listImpersonations', 'support.impersonate')]
    public function list(Request $request): JsonResponse
    {
        $this->service->expireDue();
        $qb = $this->em->createQueryBuilder()->select('a')->from(SupportAccess::class, 'a')->where('a.kind = :k')->setParameter('k', SupportAccess::IMPERSONATION);
        foreach (['operatorId' => 'a.operator', 'targetUserId' => 'a.targetUser'] as $name => $field) {
            if (is_string($value = $request->query->get($name)) && $value !== '') {
                $qb->andWhere("IDENTITY({$field}) = :{$name}")->setParameter($name, $value);
            }
        }
        if (is_string($status = $request->query->get('status')) && $status !== '') {
            $qb->andWhere('a.status = :status')->setParameter('status', $status);
        }
        foreach (['from' => '>=', 'to' => '<='] as $bound => $sign) {
            if (is_string($value = $request->query->get($bound)) && $value !== '') {
                try {
                    $qb->andWhere("a.createdAt {$sign} :{$bound}")->setParameter($bound, new \DateTimeImmutable($value));
                } catch (\Exception) {
                    throw ProblemException::invalid($bound, 'RFC 3339 time');
                }
            }
        }

        return $this->json(Page::from($request)->query($qb, 'a', ['a.reason'], ['startedAt' => 'a.createdAt', 'expiresAt' => 'a.expiresAt', 'status' => 'a.status'], '-startedAt', fn (SupportAccess $a) => $this->service->impersonationView($a)));
    }

    #[Op('POST', '/impersonations', 'createImpersonation', 'support.impersonate')]
    public function create(Request $request, #[CurrentUser] User $operator): JsonResponse
    {
        $settings = $this->settings->get();
        $settings['enabled'] || throw ProblemException::conflict('impersonation.disabled');
        $body = Body::from($request);
        $reason = $body->string('reason', 10, 500);
        $mode = $body->string('mode');
        in_array($mode, ['view', 'act'], true) || throw ProblemException::invalid('mode', 'view or act');
        $minutes = $body->optionalInt('durationMinutes', 5, 60) ?? 30;
        $minutes > $settings['maxMinutes'] && throw new ProblemException(422, 'impersonation.duration_invalid', ['max' => $settings['maxMinutes']]);
        $mode === 'act' && $this->access->require(null, 'support.impersonate.act');

        $target = $this->em->find(User::class, $body->string('targetUserId', 1, 26)) ?? throw ProblemException::notFound('user.not_found');
        $target->isOperator() && throw new ProblemException(403, 'impersonation.forbidden_target');
        $scope = $this->service->scopeOf($target);
        $scope['customerId'] === null && throw ProblemException::notFound('user.not_found'); // not a customer user: nothing to see

        $pending = $mode === 'act' && $settings['requireCustomerApprovalForAct'];
        $access = new SupportAccess(SupportAccess::IMPERSONATION, null, 'subscription', null, $reason, [], 'operator', $operator, $minutes, $pending ? 'pending_approval' : 'active', null, $mode, $operator, $target);
        $token = BearerTokenAuthenticator::IMPERSONATION_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $access->setTokenHash(hash('sha256', $token));
        $this->em->persist($access);
        $this->em->flush();

        $metadata = ['impersonation_id' => $access->getId(), 'mode' => $mode, 'target_user_id' => $target->getId(), 'duration_minutes' => $minutes, 'reason' => $reason];
        $context = ['category' => 'support', 'customer_id' => $scope['customerId'], 'subscription_id' => $scope['subscriptionId'], 'resource' => ['type' => 'impersonation', 'id' => $access->getId()]];
        $this->audit->log('support.impersonation.requested', $context + ['actor' => ['type' => 'user', 'id' => $operator->getId()], 'metadata' => $metadata]);
        $ids = array_filter(['customerId' => $scope['customerId'], 'subscriptionId' => $scope['subscriptionId']]);
        if ($pending) {
            $this->events->publish('support.impersonation_requested', ['operator' => $operator->getName(), 'target' => $target->getName(), 'mode' => $mode, 'reason' => $reason], $ids);

            return $this->json($this->service->impersonationView($access) + ['token' => $token], 202);
        }
        $this->audit->log('support.impersonation.started', $context + ['actor' => ['type' => 'user', 'id' => $operator->getId()], 'metadata' => $metadata]);
        $settings['notifyCustomer'] && $this->events->publish('support.impersonation_started', ['operator' => $operator->getName(), 'target' => $target->getName(), 'mode' => $mode, 'expiresAt' => (string) Wire::iso($access->getExpiresAt()), 'reason' => $reason], $ids);

        return $this->json($this->service->impersonationView($access) + ['token' => $token], 201);
    }

    #[Op('GET', '/impersonations/current', 'getCurrentImpersonation', 'authenticated')]
    public function current(Request $request): JsonResponse
    {
        $access = $request->attributes->get('_impersonation');

        return $access instanceof SupportAccess ? $this->json($this->service->impersonationView($access, true)) : throw ProblemException::notFound('impersonation.not_found');
    }

    #[Op('DELETE', '/impersonations/{impersonationId}', 'endImpersonation', 'authenticated')]
    public function end(string $impersonationId, Request $request, #[CurrentUser] User $user): Response
    {
        $own = $request->attributes->get('_impersonation');
        $own instanceof SupportAccess || $this->access->require(null, 'support.impersonate'); // the operator ends it from their own session
        $access = $own instanceof SupportAccess ? $own : $this->em->find(SupportAccess::class, $impersonationId);
        if (!$access instanceof SupportAccess || !$access->isImpersonation() || $access->getId() !== $impersonationId
            || !($own instanceof SupportAccess) && $access->getOperator()?->getId() !== $user->getId()) {
            throw ProblemException::notFound('impersonation.not_found');
        }
        in_array($access->getStatus(), ['active', 'pending_approval'], true) && $this->service->end($access, 'ended', $own instanceof SupportAccess ? ($access->getOperator()?->getId() ?? 'system') : $user->getId());

        return new Response(status: 204);
    }
}
