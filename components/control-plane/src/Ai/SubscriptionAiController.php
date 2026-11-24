<?php

declare(strict_types=1);

namespace App\Ai;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AiKey;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The KI of one subscription: what is in force, the consent for external providers, and the keys for the gateway. */
final class SubscriptionAiController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Entitlements $entitlements,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/ai', 'getSubscriptionAi', 'ai.use')]
    public function show(string $subscriptionId): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $month = gmdate('Y-m');
        $assignment = $this->entitlements->effective($subscription->customerId(), $subscription->getId());
        if ($assignment === null) {
            return $this->json(['enabled' => false, 'assignmentId' => null, 'scope' => null, 'models' => [], 'defaultModelId' => null, 'purposes' => [], 'monthlyTokenQuota' => null,
                'usage' => ['month' => $month, 'requests' => 0, 'tokensIn' => 0, 'tokensOut' => 0, 'quotaRemaining' => null], 'consentRequired' => false, 'externalDataConsent' => null, 'gatewayUrl' => '/ai/v1']);
        }
        $models = array_values(array_filter($this->entitlements->models($assignment), static fn ($m) => $m->isEnabled() && $m->getProvider()->isEnabled()));
        $used = $this->entitlements->used($assignment, $month);
        $quota = $assignment->getMonthlyTokenQuota();

        return $this->json([
            'enabled' => $models !== [],
            'assignmentId' => $assignment->getId(),
            'scope' => $this->entitlements->scope($assignment),
            'models' => array_map(static fn ($m) => $m->ref(), $models),
            'defaultModelId' => $assignment->getDefaultModelId(),
            'purposes' => $assignment->getPurposes(),
            'monthlyTokenQuota' => $quota,
            'usage' => $used + ['month' => $month, 'quotaRemaining' => $quota === null ? null : max(0, $quota - $used['tokensIn'] - $used['tokensOut'])],
            'consentRequired' => $this->entitlements->consentRequired($assignment),
            'externalDataConsent' => $assignment->getConsent(),
            'gatewayUrl' => '/ai/v1',
        ]);
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/ai/consent', 'grantAiConsent', 'ai.consent')]
    public function grantConsent(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $assignment = $this->entitlements->effective($subscription->customerId(), $subscription->getId()) ?? throw ProblemException::conflict('ai.no_model');
        $named = Body::from($request)->optionalList('providerIds', 1, 50) ?? throw ProblemException::invalid('providerIds', 'required');
        $shown = $this->entitlements->externalProviderIds($assignment);
        $named = array_values(array_unique(array_filter($named, 'is_string')));
        sort($named);
        $shown !== [] && $named === $shown || throw ProblemException::invalid('providerIds', 'the external providers that were shown');
        $consent = ['acceptedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'acceptedBy' => ['id' => $user->getId(), 'email' => $user->getEmail()], 'onBehalf' => $user->isOperator(), 'providerIds' => $shown];
        $assignment->setConsent($consent);
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'ai.consent_granted', $assignment->getId(), ['providers' => $shown, 'on_behalf' => $consent['onBehalf']], $subscription->customerId(), $subscription->getId());

        return $this->json($consent);
    }

    #[Op('DELETE', '/subscriptions/{subscriptionId}/ai/consent', 'revokeAiConsent', 'ai.consent')]
    public function revokeConsent(string $subscriptionId, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $assignment = $this->entitlements->effective($subscription->customerId(), $subscription->getId());
        if ($assignment?->getConsent() !== null) {
            $assignment->setConsent(null);
            $this->em->flush();
            $this->audit->recordIds($user->getEmail(), 'ai.consent_revoked', $assignment->getId(), [], $subscription->customerId(), $subscription->getId());
        }

        return new JsonResponse(null, 204);
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/ai/keys', 'listAiKeys', 'ai.keys.manage')]
    public function listKeys(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $qb = $this->em->createQueryBuilder()->select('k')->from(AiKey::class, 'k')->where('k.subscriptionId = :s')->setParameter('s', $subscription->getId());

        return $this->json(Page::from($request)->query($qb, 'k', ['k.name'], ['createdAt' => 'k.createdAt', 'lastUsedAt' => 'k.lastUsedAt'], '-createdAt', static fn (AiKey $k) => $k->toArray()));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/ai/keys', 'createAiKey', 'ai.keys.manage')]
    public function createKey(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $assignment = $this->entitlements->effective($subscription->customerId(), $subscription->getId());
        $assignment !== null && $this->entitlements->models($assignment) !== [] || throw ProblemException::conflict('ai.no_model');
        in_array('api', $assignment->getPurposes(), true) || throw new ProblemException(403, 'ai.purpose_not_allowed');
        $b = Body::from($request);
        $name = $b->string('name', 1, 80);
        $expires = null;
        if (($raw = $b->optionalString('expiresAt', 1, 40)) !== null) {
            try {
                $expires = new \DateTimeImmutable($raw);
            } catch (\Exception) {
                throw ProblemException::invalid('expiresAt', 'RFC 3339 time');
            }
            $expires > new \DateTimeImmutable() || throw ProblemException::invalid('expiresAt', 'in the future');
        }
        $secret = AiKey::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $key = new AiKey($subscription->customerId(), $subscription->getId(), $name, substr($secret, 0, 9), hash('sha256', $secret), $user->getEmail(), $expires);
        $this->em->persist($key);
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'ai.key_created', $key->getId(), ['name' => $name, 'token_prefix' => substr($secret, 0, 9)], $subscription->customerId(), $subscription->getId());

        return $this->json($key->toArray() + ['key' => $secret], 201);
    }

    #[Op('DELETE', '/subscriptions/{subscriptionId}/ai/keys/{keyId}', 'revokeAiKey', 'ai.keys.manage')]
    public function revokeKey(string $subscriptionId, string $keyId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $key = $this->em->find(AiKey::class, $keyId);
        $key !== null && $key->subscriptionId() === $subscription->getId() || throw ProblemException::notFound('aikey.not_found');

        return $this->planOrJob(
            $request,
            new Plan('ai.key.revoke', [['plan.revoke_ai_key', ['name' => $key->toArray()['name']]]], true),
            fn () => $this->jobs->enqueue('ai.key_revoke', $user, $key->toArray()['name'], ['keyId' => $key->getId()], $subscription, ['type' => 'ai_key', 'id' => $key->getId()]),
        );
    }
}
