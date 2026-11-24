<?php

declare(strict_types=1);

namespace App\Support;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Security\Access;
use App\Security\SecuritySettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Support grants (`/subscriptions/{id}/support-access*`): time-limited (at most 24 h), reasoned, revocable access of the operator to customer content,
 * visible to the customer together with every impersonation. Customers (owner/admin) grant and revoke; an operator may create one in an incident
 * (visible at once, or `pending` until the customer confirms when the subscription asks for approval).
 */
final class SupportAccessController extends ApiController
{
    public const CONTENT_TYPES = ['logs', 'env', 'database', 'backups', 'evidence', 'mail'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly SupportAccessService $service,
        private readonly SecuritySettings $security,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly ImpersonationSettings $impersonation,
    ) {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/support-access', 'listSupportAccessGrants', 'support.access.manage')]
    public function list(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $this->service->expireDue();
        $page = Page::from($request);
        $sort = $page->sortField(['createdAt', 'expiresAt'], '-createdAt');
        $status = $request->query->get('status');
        if ($status !== null && !in_array($status, ['pending', 'active', 'expired', 'revoked'], true)) {
            throw ProblemException::invalid('status', 'pending, active, expired or revoked');
        }
        $items = array_map(static fn (SupportAccess $a) => $a->toGrantArray(), $this->service->visibleIn($subscription));
        $status === null || $items = array_values(array_filter($items, static fn (array $i) => $i['status'] === $status));
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => str_starts_with($sort, '-') ? $b[$field] <=> $a[$field] : $a[$field] <=> $b[$field]);

        return $this->json($page->slice($items, static fn (array $i) => $i['reason'].' '.($i['grantedBy']['email'] ?? '')));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/support-access', 'createSupportAccessGrant', 'support.access.manage')]
    public function create(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $body = Body::from($request);
        $scope = $body->object('scope');
        $type = $scope['type'] ?? null;
        in_array($type, ['subscription', 'project', 'environment'], true) || throw ProblemException::invalid('scope.type', 'subscription, project or environment');
        $scopeId = $type === 'subscription' ? $subscription->getId() : (is_string($scope['id'] ?? null) ? $scope['id'] : throw ProblemException::invalid('scope.id', 'required'));
        if ($type === 'subscription' && isset($scope['id']) && $scope['id'] !== $subscription->getId()) {
            throw ProblemException::invalid('scope.id', 'must be the subscription');
        }
        $type === 'project' && ($this->em->find(Project::class, $scopeId)?->subscriptionId() === $subscription->getId() || throw ProblemException::invalid('scope.id', 'project of this subscription'));
        $type === 'environment' && ($this->em->find(Environment::class, $scopeId)?->subscriptionId() === $subscription->getId() || throw ProblemException::invalid('scope.id', 'environment of this subscription'));
        $reason = $body->string('reason', 5, 1000);
        $minutes = $body->int('durationMinutes', 15, 1440);
        $types = $body->optionalList('contentTypes', 0, 5) ?? self::CONTENT_TYPES;
        foreach ($types as $i => $t) {
            in_array($t, self::CONTENT_TYPES, true) || throw ProblemException::invalid("contentTypes.{$i}", implode(', ', self::CONTENT_TYPES));
        }
        $grantee = null;
        if (($granteeId = $body->optionalString('granteeUserId', 1, 26)) !== null) {
            $grantee = $this->em->find(User::class, $granteeId);
            $grantee !== null && $grantee->isOperator() || throw ProblemException::invalid('granteeUserId', 'an operator');
        }
        $byOperator = $user->isOperator();
        $status = $byOperator && $this->security->view($subscription)['supportAccessRequiresApproval'] ? 'pending' : 'active';
        $grant = new SupportAccess(SupportAccess::GRANT, $subscription, $type, $scopeId, $reason, array_values(array_unique($types)), $byOperator ? 'operator' : 'customer', $user, $minutes, $status, $grantee);
        $this->em->persist($grant);
        $this->em->flush();
        $this->audit->log('support_access.'.($status === 'active' ? 'granted' : 'requested'), $this->auditContext($grant, $user) + ['metadata' => ['grant_id' => $grant->getId(), 'scope' => $type, 'content' => implode(',', $grant->getContentTypes()), 'duration_minutes' => $minutes, 'status' => $status]]);
        $status === 'active' && $this->announceGranted($grant, $user);

        return $this->json($grant->toGrantArray(), 201);
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/support-access/{grantId}/approve', 'approveSupportAccessGrant', 'support.access.manage')]
    public function approve(string $subscriptionId, string $grantId, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $entry = $this->entry($subscription, $grantId);
        if (!in_array($entry->getStatus(), ['pending', 'pending_approval'], true)) {
            throw ProblemException::conflict('support_access.not_pending');
        }
        $entry->activate(); // the clock starts now
        $this->em->flush();
        if ($entry->isImpersonation()) {
            $scope = $this->service->scopeOf($entry->getTargetUser() ?? $user);
            $this->audit->log('support.impersonation.approved', ['category' => 'support', 'customer_id' => $scope['customerId'], 'subscription_id' => $subscription->getId(), 'resource' => ['type' => 'impersonation', 'id' => $entry->getId()], 'metadata' => ['impersonation_id' => $entry->getId(), 'mode' => $entry->getMode()]]);
            $this->audit->log('support.impersonation.started', ['category' => 'support', 'customer_id' => $scope['customerId'], 'subscription_id' => $subscription->getId(), 'resource' => ['type' => 'impersonation', 'id' => $entry->getId()], 'metadata' => ['impersonation_id' => $entry->getId(), 'mode' => $entry->getMode(), 'target_user_id' => $entry->getTargetUser()?->getId()]]);
            $this->impersonation->get()['notifyCustomer'] && $this->events->publish('support.impersonation_started', ['operator' => $entry->getOperator()?->getName() ?? '', 'target' => $entry->getTargetUser()?->getName() ?? '', 'mode' => (string) $entry->getMode(), 'expiresAt' => (string) Wire::iso($entry->getExpiresAt()), 'reason' => $entry->getReason()], array_filter(['customerId' => $scope['customerId'], 'subscriptionId' => $subscription->getId()]));

            return $this->json($entry->toGrantArray());
        }
        $this->audit->log('support_access.granted', $this->auditContext($entry, $user) + ['metadata' => ['grant_id' => $entry->getId(), 'status' => 'active', 'approved' => true]]);
        $this->announceGranted($entry, $user);

        return $this->json($entry->toGrantArray());
    }

    #[Op('DELETE', '/subscriptions/{subscriptionId}/support-access/{grantId}', 'revokeSupportAccessGrant', 'support.access.manage')]
    public function revoke(string $subscriptionId, string $grantId, #[CurrentUser] User $user): Response
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $entry = $this->entry($subscription, $grantId);
        in_array($entry->effectiveStatus(), ['pending', 'pending_approval', 'active'], true) || throw ProblemException::conflict('support_access.not_active');
        // a pending impersonation the customer turns down is `denied`
        $this->service->end($entry, $entry->getStatus() === 'pending_approval' ? 'denied' : 'revoked', $user->getId());

        return new Response(status: 204);
    }

    private function entry(Subscription $subscription, string $id): SupportAccess
    {
        foreach ($this->service->visibleIn($subscription) as $candidate) {
            if ($candidate->getId() === $id) {
                return $candidate;
            }
        }
        throw ProblemException::notFound('support_access.not_found');
    }

    /** @return array<string, mixed> */
    private function auditContext(SupportAccess $grant, User $user): array
    {
        $subscription = $grant->getSubscription();

        return [
            'actor' => ['type' => 'user', 'id' => $user->getId()], 'category' => 'support', 'customer_id' => $subscription?->customerId(), 'subscription_id' => $subscription?->getId(),
            'resource' => ['type' => 'support_access', 'id' => $grant->getId()],
        ];
    }

    private function announceGranted(SupportAccess $grant, User $by): void
    {
        $subscription = $grant->getSubscription();
        $this->events->publish('support_access.granted', ['scope' => $subscription?->getName() ?? '', 'expiresAt' => (string) Wire::iso($grant->getExpiresAt()), 'by' => $grant->getGrantedByType() === 'operator' ? 'support' : $by->getName()], array_filter(['customerId' => $subscription?->customerId(), 'subscriptionId' => $subscription?->getId(), 'grantId' => $grant->getId()]));
    }
}
