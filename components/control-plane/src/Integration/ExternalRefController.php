<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** External identifiers: which resource is which entity in an integration (contracts/integrations.md, section 6). */
final class ExternalRefController extends ApiController
{
    public function __construct(private readonly ExternalRefs $refs, private readonly Integrations $integrations, private readonly Audit $audit)
    {
    }

    #[Op('GET', '/external-refs/resolve', 'resolveExternalRef', 'integration.read')]
    public function resolve(Request $request): JsonResponse
    {
        $integration = $this->integrations->find((string) $request->query->get('integrationId', ''));
        $externalId = (string) $request->query->get('externalId', '');
        $externalId !== '' && strlen($externalId) <= 200 || throw ProblemException::invalid('externalId', 'text of 1-200 characters');
        $type = $request->query->get('resourceType');
        $type === null || in_array($type, ExternalRefs::TYPES, true) || throw ProblemException::invalid('resourceType', 'one of: '.implode(', ', ExternalRefs::TYPES));
        $items = array_map(fn ($ref) => ['resourceType' => $ref->resourceType, 'resourceId' => $ref->resourceId, 'externalRef' => $this->refs->view($ref, $integration)], $this->refs->resolve($integration, $externalId, is_string($type) ? $type : null));

        return $this->json(Page::from($request)->slice($items, static fn (array $m) => $m['resourceType']));
    }

    #[Op('PUT', '/external-refs/{resourceType}/{resourceId}/{integrationId}', 'setExternalRef', 'integration.manage')]
    public function set(string $resourceType, string $resourceId, string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        in_array($resourceType, ExternalRefs::TYPES, true) || throw ProblemException::notFound('externalref.resource_not_found');
        $integration = $this->integrations->find($integrationId);
        $b = Body::from($request);
        $ref = $this->refs->set($integration, $resourceType, $resourceId, $b->string('externalId', 1, 200), $b->optionalString('url', 1, 500));
        $this->audit->record($user->getEmail(), 'external_ref.set', $resourceId, ['resource_type' => $resourceType, 'resource_id' => $resourceId, 'integration_id' => $integration->id, 'external_hash' => substr(hash('sha256', $ref->externalId), 0, 8)]);

        return $this->json($this->refs->view($ref, $integration));
    }

    #[Op('DELETE', '/external-refs/{resourceType}/{resourceId}/{integrationId}', 'removeExternalRef', 'integration.manage')]
    public function remove(string $resourceType, string $resourceId, string $integrationId, #[CurrentUser] User $user): Response
    {
        in_array($resourceType, ExternalRefs::TYPES, true) || throw ProblemException::notFound('externalref.not_found');
        $integration = $this->integrations->find($integrationId);
        $this->refs->remove($integration, $resourceType, $resourceId);
        $this->audit->record($user->getEmail(), 'external_ref.removed', $resourceId, ['resource_type' => $resourceType, 'resource_id' => $resourceId, 'integration_id' => $integration->id]);

        return new Response(status: 204);
    }
}
