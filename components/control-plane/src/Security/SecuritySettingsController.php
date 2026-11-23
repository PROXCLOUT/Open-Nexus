<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Audit\Audit;
use App\Auth\Authentication;
use App\Entity\Subscription;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Sign-in security of a subscription: MFA requirement, session length, IP allow list, support access mode: only stricter than the tier allows. */
final class SecuritySettingsController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly SecuritySettings $settings,
        private readonly EntityManagerInterface $em,
        private readonly Authentication $auth,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/security-settings', 'getSubscriptionSecuritySettings', 'subscription.security.manage')]
    public function show(string $subscriptionId): JsonResponse
    {
        return $this->json($this->settings->view($this->access->load(Subscription::class, $subscriptionId)));
    }

    #[Op('PUT', '/subscriptions/{subscriptionId}/security-settings', 'setSubscriptionSecuritySettings', 'subscription.security.manage')]
    public function update(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $before = $this->settings->view($subscription);
        $body = Body::from($request);
        $this->settings->update($subscription, $body, $this->auth->ip(), $user->isOperator());
        $this->em->flush();
        $after = $this->settings->view($subscription);
        $changed = array_keys(array_filter($after, static fn (mixed $value, string $key) => $key !== 'limits' && $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        $this->audit->log('settings.section.changed', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'customer_id' => $subscription->customerId(), 'subscription_id' => $subscription->getId(),
            'resource' => ['type' => 'subscription', 'id' => $subscription->getId()],
            'metadata' => ['section' => 'subscription.security', 'fields' => implode(',', $changed), 'mfa_requirement' => $after['mfaRequirement'], 'session_max_age_hours' => $after['sessionMaxAgeHours'], 'ip_allowlist_entries' => count($after['ipAllowlist'])],
        ]);

        return $this->json($after);
    }
}
