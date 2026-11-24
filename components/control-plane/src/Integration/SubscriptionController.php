<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\IntegrationCard;
use App\Entity\IntegrationSubscription;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Event subscriptions and data cards of an integration (contracts/integrations.md, sections 5 and 7): definitions only, execution is in the listeners and `CardRenderer`. */
final class SubscriptionController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Integrations $integrations,
        private readonly Definitions $definitions,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/system/integrations/{integrationId}/subscriptions', 'listIntegrationSubscriptions', 'integration.read')]
    public function list(string $integrationId, Request $request): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $views = array_map($this->integrations->subscriptionView(...), $this->em->getRepository(IntegrationSubscription::class)->findBy(['integrationId' => $i->id], ['createdAt' => 'ASC']));

        return $this->json(Page::from($request)->slice($views, static fn (array $s) => $s['name']));
    }

    #[Op('POST', '/system/integrations/{integrationId}/subscriptions', 'createIntegrationSubscription', 'integration.manage')]
    public function create(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $b = Body::from($request)->all();
        $def = $this->definitions->subscription($b, $i->key);
        $this->assertTarget($i, $def);
        $sub = new IntegrationSubscription($i->id, 'sub', $def, ($b['enabled'] ?? true) !== false);
        $this->em->persist($sub);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.subscription.created', $i->id, ['integration' => $i->key, 'subscription_id' => $sub->id, 'pattern' => $def['eventPattern']]);

        return $this->json($this->integrations->subscriptionView($sub), 201);
    }

    #[Op('GET', '/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', 'getIntegrationSubscription', 'integration.read')]
    public function show(string $integrationId, string $integrationSubscriptionId): JsonResponse
    {
        return $this->json($this->integrations->subscriptionView($this->find($integrationId, $integrationSubscriptionId)));
    }

    #[Op('PUT', '/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', 'updateIntegrationSubscription', 'integration.manage')]
    public function update(string $integrationId, string $integrationSubscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sub = $this->find($integrationId, $integrationSubscriptionId);
        $i = $this->integrations->find($integrationId);
        $b = Body::from($request)->all();
        $def = $this->definitions->subscription($b, $i->key);
        $this->assertTarget($i, $def);
        $sub->replace($def, ($b['enabled'] ?? $sub->enabled) !== false);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.subscription.updated', $i->id, ['integration' => $i->key, 'subscription_id' => $sub->id]);

        return $this->json($this->integrations->subscriptionView($sub));
    }

    #[Op('DELETE', '/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', 'deleteIntegrationSubscription', 'integration.manage')]
    public function delete(string $integrationId, string $integrationSubscriptionId, #[CurrentUser] User $user): Response
    {
        $sub = $this->find($integrationId, $integrationSubscriptionId);
        $this->em->remove($sub);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.subscription.deleted', $integrationId, ['subscription_id' => $integrationSubscriptionId]);

        return new Response(status: 204);
    }

    #[Op('GET', '/system/integrations/{integrationId}/cards', 'listIntegrationCards', 'integration.read')]
    public function cards(string $integrationId, Request $request): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $views = array_map($this->integrations->partView(...), $this->em->getRepository(IntegrationCard::class)->findBy(['integrationId' => $i->id], ['key' => 'ASC']));

        return $this->json(Page::from($request)->slice($views, static fn (array $c) => $c['key']));
    }

    #[Op('POST', '/system/integrations/{integrationId}/cards', 'createIntegrationCard', 'integration.manage')]
    public function createCard(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $b = Body::from($request)->all();
        $def = $this->definitions->card($b);
        $this->em->getRepository(IntegrationCard::class)->findOneBy(['integrationId' => $i->id, 'key' => $def['key']]) === null || throw ProblemException::conflict('integrationcard.exists');
        $this->assertReadAction($i, $def['actionKey']);
        $card = new IntegrationCard($i->id, $def['key'], $def, ($b['enabled'] ?? true) !== false);
        $this->em->persist($card);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.card.created', $i->id, ['integration' => $i->key, 'card' => $card->key]);

        return $this->json($this->integrations->partView($card), 201);
    }

    #[Op('GET', '/system/integrations/{integrationId}/cards/{cardKey}', 'getIntegrationCard', 'integration.read')]
    public function card(string $integrationId, string $cardKey): JsonResponse
    {
        $i = $this->integrations->find($integrationId);

        return $this->json($this->integrations->partView($this->integrations->card($i, $cardKey)));
    }

    #[Op('PUT', '/system/integrations/{integrationId}/cards/{cardKey}', 'updateIntegrationCard', 'integration.manage')]
    public function updateCard(string $integrationId, string $cardKey, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $card = $this->integrations->card($i, $cardKey);
        $b = Body::from($request)->all();
        ($b['key'] ?? $cardKey) === $cardKey || throw ProblemException::invalid('key', 'immutable');
        $def = $this->definitions->card($b + ['key' => $cardKey]);
        $this->assertReadAction($i, $def['actionKey']);
        $card->replace($def, ($b['enabled'] ?? $card->enabled) !== false);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.card.updated', $i->id, ['integration' => $i->key, 'card' => $cardKey]);

        return $this->json($this->integrations->partView($card));
    }

    #[Op('DELETE', '/system/integrations/{integrationId}/cards/{cardKey}', 'deleteIntegrationCard', 'integration.manage')]
    public function deleteCard(string $integrationId, string $cardKey, #[CurrentUser] User $user): Response
    {
        $i = $this->integrations->find($integrationId);
        $this->em->remove($this->integrations->card($i, $cardKey));
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.card.deleted', $i->id, ['integration' => $i->key, 'card' => $cardKey]);

        return new Response(status: 204);
    }

    private function find(string $integrationId, string $subscriptionId): IntegrationSubscription
    {
        $i = $this->integrations->find($integrationId);
        $sub = $this->em->find(IntegrationSubscription::class, $subscriptionId);

        return $sub !== null && $sub->integrationId === $i->id ? $sub : throw ProblemException::notFound('integrationsubscription.not_found');
    }

    /** @param array<string, mixed> $def */
    private function assertTarget(\App\Entity\Integration $i, array $def): void
    {
        isset($def['target']['actionKey']) && $this->integrations->action($i, (string) $def['target']['actionKey']);
    }

    /** A card shows data, so its action must only read (`422 integrationcard.action_not_read`) */
    private function assertReadAction(\App\Entity\Integration $i, string $actionKey): void
    {
        $action = $this->integrations->action($i, $actionKey);
        ($action->def['sideEffects'] ?? 'write') === 'read' || throw new ProblemException(422, 'integrationcard.action_not_read');
    }
}
