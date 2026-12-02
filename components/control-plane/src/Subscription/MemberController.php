<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Entity\Subscription;
use App\Entity\User;
use App\Identity\Members;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Team of a subscription: developer, editor, readonly. Customer owners/admins have implicit access and are not listed. */
final class MemberController extends ApiController
{
    public function __construct(private readonly Access $access, private readonly Members $members, private readonly \App\Support\ContentAccess $content, private readonly \App\Audit\Audit $audit)
    {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/members', 'listSubscriptionMembers', 'subscription.members.manage')]
    public function list(string $subscriptionId, Request $request): JsonResponse
    {
        return $this->json($this->members->page(Page::from($request), $this->access->load(Subscription::class, $subscriptionId)));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/members', 'addSubscriptionMember', 'subscription.members.manage')]
    public function add(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $this->content->members($user, $subscription->getCustomer(), $subscription, 'addSubscriptionMember');

        $invited = $this->members->invite($subscription, Body::from($request), $user);

        return $this->json(Members::view($invited['membership']) + ['passwordLink' => $invited['passwordLink']], 201);
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/members/{userId}/password-link', 'createSubscriptionMemberPasswordLink', 'subscription.members.manage')]
    public function passwordLink(string $subscriptionId, string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $this->content->members($user, $subscription->getCustomer(), $subscription, 'createSubscriptionMemberPasswordLink');
        $membership = $this->members->find($subscription, $userId, 'member.not_found');

        return $this->json($this->members->link($membership->getUser(), $user, $subscription, Body::from($request)), 201);
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/members/{userId}', 'getSubscriptionMember', 'subscription.members.manage')]
    public function show(string $subscriptionId, string $userId): JsonResponse
    {
        $membership = $this->members->find($this->access->load(Subscription::class, $subscriptionId), $userId, 'member.not_found');

        return $this->json(Members::view($membership) + ['security' => $this->members->security($membership->getUser())]);
    }

    #[Op('PATCH', '/subscriptions/{subscriptionId}/members/{userId}', 'updateSubscriptionMember', 'subscription.members.manage')]
    public function update(string $subscriptionId, string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $this->content->members($user, $subscription->getCustomer(), $subscription, 'updateSubscriptionMember');
        $membership = $this->members->find($subscription, $userId, 'member.not_found');
        $before = $membership->getRole()->value;
        $changed = $this->members->update($membership, Body::from($request), $subscription, $user);
        $changed === [] || $this->audit->log('member.updated', [
            'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'user', 'id' => $userId],
            'customer_id' => $subscription->getCustomer()->getId(), 'subscription_id' => $subscription->getId(),
            'metadata' => ['previous_role' => $before, 'new_role' => $membership->getRole()->value, 'status' => $membership->getStatus(), 'changed' => $changed],
        ]);

        return $this->json(Members::view($membership));
    }

    #[Op('DELETE', '/subscriptions/{subscriptionId}/members/{userId}', 'removeSubscriptionMember', 'subscription.members.manage')]
    public function remove(string $subscriptionId, string $userId): Response
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $this->members->remove($this->members->find($subscription, $userId, 'member.not_found'));

        return new Response(status: 204);
    }
}
