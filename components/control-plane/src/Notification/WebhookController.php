<?php

declare(strict_types=1);

namespace App\Notification;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Webhook;
use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Outgoing webhooks per subscription (`webhook.manage`) and platform-wide (operators). Format: contracts/webhooks.md */
final class WebhookController extends ApiController
{
    private const MAX_PER_SCOPE = 20;

    public function __construct(
        private readonly Access $access,
        private readonly EntityManagerInterface $em,
        private readonly UrlGuard $guard,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/webhooks', 'listSubscriptionWebhooks', 'webhook.manage')]
    public function listForSubscription(string $subscriptionId, Request $request): JsonResponse
    {
        return $this->list($request, $this->access->load(Subscription::class, $subscriptionId)->getId());
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/webhooks', 'createSubscriptionWebhook', 'webhook.manage')]
    public function createForSubscription(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);

        return $this->create($request, $user, $subscription);
    }

    #[Op('DELETE', '/subscriptions/{subscriptionId}/webhooks/{webhookId}', 'deleteSubscriptionWebhook', 'webhook.manage')]
    public function deleteForSubscription(string $subscriptionId, string $webhookId, #[CurrentUser] User $user): Response
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);

        return $this->delete($webhookId, $subscription, $user);
    }

    #[Op('GET', '/system/webhooks', 'listSystemWebhooks', 'system.read')]
    public function listSystem(Request $request): JsonResponse
    {
        return $this->list($request, null);
    }

    #[Op('POST', '/system/webhooks', 'createSystemWebhook', 'system.update')]
    public function createSystem(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->create($request, $user, null);
    }

    #[Op('DELETE', '/system/webhooks/{webhookId}', 'deleteSystemWebhook', 'system.update')]
    public function deleteSystem(string $webhookId, #[CurrentUser] User $user): Response
    {
        return $this->delete($webhookId, null, $user);
    }

    private function list(Request $request, ?string $subscriptionId): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('w')->from(Webhook::class, 'w');
        $subscriptionId === null ? $qb->where('w.subscriptionId IS NULL') : $qb->where('w.subscriptionId = :s')->setParameter('s', $subscriptionId);

        return $this->json(Page::from($request)->query($qb, 'w', ['w.url'], ['createdAt' => 'w.createdAt', 'url' => 'w.url'], 'createdAt', static fn (Webhook $w) => $w->toArray()));
    }

    private function create(Request $request, User $user, ?Subscription $subscription): JsonResponse
    {
        $body = Body::from($request);
        $url = $body->string('url', 1, 2048);
        $events = $body->optionalList('events', 1, 20) ?? throw ProblemException::invalid('events', 'required');
        foreach ($events as $event) {
            if (!is_string($event) || !preg_match('/^(\*|[a-z][a-z0-9_]*(\.[a-z0-9_]+)*(\.\*)?)$/', $event)) {
                throw ProblemException::invalid('events', 'keys like update.applied, prefixes like update.* or *');
            }
        }
        try {
            $this->guard->check($url);
        } catch (UnsafeWebhookUrl $e) {
            throw new ProblemException(422, 'webhook.url_forbidden', ['reason' => $e->reason]);
        }
        if ($this->em->getRepository(Webhook::class)->count(['subscriptionId' => $subscription?->getId()]) >= self::MAX_PER_SCOPE) {
            throw ProblemException::conflict('webhook.limit_reached');
        }

        $secret = 'whsec_'.bin2hex(random_bytes(24));
        $webhook = new Webhook($subscription?->getId(), $url, $secret, array_values(array_unique($events)));
        $this->em->persist($webhook);
        $this->audit->record($user->getEmail(), 'webhook.create', $subscription?->getName() ?? 'system', ['webhookId' => $webhook->getId(), 'url' => $url], $subscription);
        $this->em->flush();

        return $this->json($webhook->toArray() + ['secret' => $secret], 201);
    }

    private function delete(string $webhookId, ?Subscription $subscription, User $user): Response
    {
        $webhook = $this->em->getRepository(Webhook::class)->findOneBy(['id' => $webhookId, 'subscriptionId' => $subscription?->getId()])
            ?? throw ProblemException::notFound('webhook.not_found');
        $this->audit->record($user->getEmail(), 'webhook.delete', $subscription?->getName() ?? 'system', ['webhookId' => $webhookId], $subscription);
        $this->em->remove($webhook);
        $this->em->flush();

        return new Response(status: 204);
    }
}
