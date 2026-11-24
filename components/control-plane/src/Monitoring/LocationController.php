<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MonitorLocation;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Tag `Monitoring`, operators: check locations. An agent token is shown exactly once (creation, rotation) and only its hash is stored;
 * it opens nothing but the two agent calls (`AgentController`).
 */
final class LocationController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Locations $locations, private readonly Audit $audit)
    {
    }

    #[Op('GET', '/system/monitoring/locations', 'listMonitorLocations', 'monitor.system.manage')]
    public function list(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'kind', 'status'], 'name');
        $items = array_map(fn (MonitorLocation $l) => $this->view($l), $this->locations->all());
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => ($a['kind'] === 'builtin' ? 0 : 1) <=> ($b['kind'] === 'builtin' ? 0 : 1) ?: strcmp((string) $a[$field], (string) $b[$field]) * (str_starts_with($sort, '-') ? -1 : 1));

        return $this->json($page->slice($items, static fn (array $i) => $i['name'].' '.$i['kind']));
    }

    #[Op('POST', '/system/monitoring/locations', 'createMonitorLocation', 'monitor.system.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $name = $body->string('name', 1, 60);
        $kind = $body->string('kind', 1, 16);
        in_array($kind, ['agent', 'third_party'], true) || throw ProblemException::invalid('kind', 'agent or third_party');
        foreach ($this->locations->all() as $existing) {
            strcasecmp($existing->getName(), $name) === 0 && throw ProblemException::conflict('monitor_location.exists');
        }
        $token = null;
        if ($kind === 'agent') {
            [$token, $prefix] = Locations::newToken();
            $hash = Locations::hash($token);
        } else {
            $inbound = Body::of($body->optionalObject('thirdParty') ?? [])->optionalString('inboundToken', 16, 200);
            $hash = $inbound === null ? null : Locations::hash($inbound);
            $prefix = null;
        }
        $location = new MonitorLocation($name, $kind, $body->optionalString('region', 1, 40), $body->optionalBool('enabled') ?? true, $hash, $prefix);
        $this->em->persist($location);
        $this->em->flush();
        $this->audit->log('monitor_location.created', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'category' => 'configuration', 'resource' => ['type' => 'monitor_location', 'id' => $location->getId()], 'metadata' => ['name' => $name, 'kind' => $kind]]);

        return $this->json($this->view($location) + ['agentToken' => $token], 201);
    }

    #[Op('PATCH', '/system/monitoring/locations/{locationId}', 'updateMonitorLocation', 'monitor.system.manage')]
    public function update(string $locationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $location = $this->locations->find($locationId);
        $body = Body::from($request);
        $location->update($body->optionalString('name', 1, 60), $body->optionalString('region', 1, 40), $body->has('region'), $body->optionalBool('enabled'));
        $token = null;
        if ($body->optionalBool('rotateToken') === true) {
            $location->getKind() === 'agent' || throw ProblemException::invalid('rotateToken', 'only agent locations have a token');
            [$token, $prefix] = Locations::newToken();
            $location->replaceToken(Locations::hash($token), $prefix); // the old token is invalid from this moment
        }
        $this->em->flush();
        $this->audit->log($token === null ? 'monitor_location.updated' : 'monitor_location.token_rotated', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'category' => $token === null ? 'configuration' : 'secret', 'resource' => ['type' => 'monitor_location', 'id' => $location->getId()], 'metadata' => ['fields' => implode(',', array_keys($body->all()))]]);

        return $this->json($this->view($location) + ['agentToken' => $token]);
    }

    #[Op('DELETE', '/system/monitoring/locations/{locationId}', 'deleteMonitorLocation', 'monitor.system.manage')]
    public function delete(string $locationId, #[CurrentUser] User $user): JsonResponse
    {
        $location = $this->locations->find($locationId);
        $location->isBuiltin() && throw ProblemException::conflict('monitor_location.builtin');
        $stranded = $this->locations->onlyExternal($location->getId());
        $stranded === [] || throw ProblemException::conflict('monitor_location.in_use', ['monitors' => count($stranded)]);
        foreach ($this->locations->monitorsUsing($location->getId()) as $monitor) {
            $monitor->configure($monitor->getSpec(), $monitor->getIntervalSeconds(), array_values(array_diff($monitor->getLocations(), [$location->getId()])), $monitor->getFailuresBeforeDown());
        }
        $this->em->getConnection()->executeStatement('DELETE FROM monitor_results WHERE location_id = ?', [$location->getId()]);
        $this->em->remove($location); // and with it the token hash: the token is invalid
        $this->em->flush();
        $this->audit->log('monitor_location.deleted', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'category' => 'configuration', 'resource' => ['type' => 'monitor_location', 'id' => $locationId], 'metadata' => ['name' => $location->getName()]]);

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> `MonitorLocation` */
    private function view(MonitorLocation $location): array
    {
        return $location->toArray(count($this->locations->monitorsUsing($location->getId())));
    }
}
