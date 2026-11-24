<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\IntegrationDelivery;
use App\Entity\IntegrationRoute;
use App\Entity\User;
use App\Entity\Wire;
use App\Integration\Inbound\ProcessDelivery;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Inbound routes ("custom routes") of an integration and their delivery log (contracts/integrations.md, section 3). */
final class RouteController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Integrations $integrations,
        private readonly Definitions $definitions,
        private readonly Automations $automations,
        private readonly JobQueue $jobs,
        private readonly MessageBusInterface $bus,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/system/integrations/{integrationId}/routes', 'listIntegrationRoutes', 'integration.read')]
    public function list(string $integrationId, Request $request): JsonResponse
    {
        $i = $this->integrations->find($integrationId);

        $views = array_map(fn (IntegrationRoute $r) => $this->integrations->routeView($i, $r), $this->integrations->routes($i));

        return $this->json(Page::from($request)->slice($views, static fn (array $r) => $r['key'].' '.($r['description'] ?? '')));
    }

    #[Op('POST', '/system/integrations/{integrationId}/routes', 'createIntegrationRoute', 'integration.manage')]
    public function create(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $b = Body::from($request)->all();
        $def = $this->definitions->route($b, $i->key);
        $this->em->getRepository(IntegrationRoute::class)->findOneBy(['integrationId' => $i->id, 'key' => $def['key']]) === null || throw ProblemException::conflict('integrationroute.exists');
        $route = new IntegrationRoute($i->id, $def['key'], $def, ($b['enabled'] ?? true) !== false);
        $this->em->persist($route);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.route.created', $i->id, ['integration' => $i->key, 'route' => $route->key, 'verification' => $def['verification']['type']]);

        return $this->json($this->integrations->routeView($i, $route), 201);
    }

    #[Op('GET', '/system/integrations/{integrationId}/routes/{routeKey}', 'getIntegrationRoute', 'integration.read')]
    public function show(string $integrationId, string $routeKey): JsonResponse
    {
        $i = $this->integrations->find($integrationId);

        return $this->json($this->integrations->routeView($i, $this->integrations->route($i, $routeKey)));
    }

    #[Op('PUT', '/system/integrations/{integrationId}/routes/{routeKey}', 'updateIntegrationRoute', 'integration.manage')]
    public function update(string $integrationId, string $routeKey, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $route = $this->integrations->route($i, $routeKey);
        $b = Body::from($request)->all();
        ($b['key'] ?? $routeKey) === $routeKey || throw ProblemException::invalid('key', 'immutable');
        $def = $this->definitions->route($b + ['key' => $routeKey], $i->key);
        $changed = array_keys(array_filter($def, static fn ($v, $k) => ($route->def[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        $route->replace($def, ($b['enabled'] ?? $route->enabled) !== false);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.route.updated', $i->id, ['integration' => $i->key, 'route' => $routeKey, 'fields' => $changed]);

        return $this->json($this->integrations->routeView($i, $route));
    }

    #[Op('DELETE', '/system/integrations/{integrationId}/routes/{routeKey}', 'deleteIntegrationRoute', 'integration.manage')]
    public function delete(string $integrationId, string $routeKey, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $route = $this->integrations->route($i, $routeKey);
        $using = $this->automations->usingIntegration($i->key, null, $route->key);
        $steps = [['plan.delete_integration_route', ['route' => $route->key]]];
        $using === [] || $steps[] = ['plan.integration_automations_broken', ['count' => count($using)]];

        return $this->planOrJob($request, new Plan('integration.route.delete', $steps, true), fn () => $this->jobs->enqueue('integration.route_delete', $user, $route->key, ['routeId' => $route->id], null, ['type' => 'integration', 'id' => $i->id]));
    }

    #[Op('GET', '/system/integrations/{integrationId}/deliveries', 'listIntegrationDeliveries', 'integration.read')]
    public function deliveries(string $integrationId, Request $request): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $qb = $this->em->createQueryBuilder()->select('d')->from(IntegrationDelivery::class, 'd')->where('d.integrationId = :i')->setParameter('i', $i->id);
        foreach (['routeKey' => 'd.routeKey', 'status' => 'd.status'] as $param => $field) {
            is_string($v = $request->query->get($param)) && $qb->andWhere("{$field} = :f_{$param}")->setParameter('f_'.$param, $v);
        }

        return $this->json(Page::from($request)->query($qb, 'd', ['d.routeKey', 'd.eventKey', 'd.dedupeKey'], ['receivedAt' => 'd.receivedAt', 'status' => 'd.status'], '-receivedAt', fn (IntegrationDelivery $d) => $this->deliveryView($d, false)));
    }

    #[Op('GET', '/system/integrations/{integrationId}/deliveries/{deliveryId}', 'getIntegrationDelivery', 'integration.read')]
    public function delivery(string $integrationId, string $deliveryId): JsonResponse
    {
        return $this->json($this->deliveryView($this->findDelivery($this->integrations->find($integrationId)->id, $deliveryId), true));
    }

    #[Op('POST', '/system/integrations/{integrationId}/deliveries/{deliveryId}/redeliver', 'redeliverIntegrationDelivery', 'integration.manage')]
    public function redeliver(string $integrationId, string $deliveryId, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $original = $this->findDelivery($i->id, $deliveryId);
        in_array($original->status, ['processed', 'failed'], true) || throw ProblemException::conflict('integrationdelivery.not_redeliverable');
        $original->rawEnc !== null || throw ProblemException::conflict('integrationdelivery.payload_unavailable');
        $copy = new IntegrationDelivery($i->id, $original->routeKey);
        $copy->redeliveryOf = $original->id;
        $copy->sourceIp = $original->sourceIp;
        $copy->requestId = $original->requestId;
        $copy->sizeBytes = $original->sizeBytes;
        $copy->verification = ['result' => 'ok', 'type' => (string) ($original->verification['type'] ?? 'none')];
        $copy->dedupeKey = $original->dedupeKey;
        $copy->payload = $original->payload;
        $copy->rawEnc = $original->rawEnc;
        $this->em->persist($copy);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.delivery.redelivered', $copy->id, ['integration' => $i->key, 'original' => $original->id]);
        $this->bus->dispatch(new ProcessDelivery($copy->id));
        $this->em->refresh($copy);

        return $this->json($this->deliveryView($copy, true), 202);
    }

    private function findDelivery(string $integrationId, string $id): IntegrationDelivery
    {
        $d = $this->em->find(IntegrationDelivery::class, $id);

        return $d !== null && $d->integrationId === $integrationId ? $d : throw ProblemException::notFound('integrationdelivery.not_found');
    }

    /** @return array<string, mixed> */
    private function deliveryView(IntegrationDelivery $d, bool $withPayload): array
    {
        return [
            'id' => $d->id, 'integrationId' => $d->integrationId, 'routeKey' => $d->routeKey, 'receivedAt' => Wire::iso($d->receivedAt), 'status' => $d->status,
            'verification' => $d->verification, 'dedupeKey' => $d->dedupeKey, 'duplicateOf' => $d->duplicateOf, 'eventKey' => $d->eventKey, 'error' => $d->error,
            'sourceIp' => $d->sourceIp, 'requestId' => $d->requestId, 'sizeBytes' => $d->sizeBytes, 'durationMs' => $d->durationMs, 'redeliveryOf' => $d->redeliveryOf,
        ] + ($withPayload ? ['payload' => $d->payload] : []);
    }
}
