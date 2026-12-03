<?php

declare(strict_types=1);

namespace App\Hosting\Ports;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Service;
use App\Entity\ServicePort;
use App\Entity\User;
use App\Project\Environments;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Public TCP/UDP ports of a service (Tag `Services`): list, publish, close. The rules live in `ServicePorts`. */
final class ServicePortController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly ServicePorts $ports,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/services/{serviceId}/ports', 'listServicePorts', 'service.read')]
    public function list(string $serviceId): JsonResponse
    {
        $service = $this->service($serviceId);
        $host = $this->ports->host($service->getEnvironment()->getProject()->getNode());
        $project = $service->getEnvironment()->getProject();
        [$min, $max] = $this->ports->range();

        return $this->json([
            'items' => array_map(static fn (ServicePort $p) => $p->toArray($host), $this->ports->ofService($service)),
            'host' => $host,
            'used' => $this->ports->count($project->getSubscription()),
            'max' => (int) ($project->getSubscription()->effectiveLimits()['maxPublicPorts'] ?? 0),
            'rangeMin' => $min,
            'rangeMax' => $max,
            'anyPort' => $this->access->can('node.manage'),
        ]);
    }

    #[Op('POST', '/services/{serviceId}/ports', 'createServicePort', 'service.manage')]
    public function create(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->service($serviceId);
        Environments::assertUsable($service->getEnvironment());
        $body = Body::from($request);
        $protocol = $body->string('protocol', 3, 3);
        $port = $this->ports->add($service, $protocol, $body->int('targetPort', 1, 65535), $body->optionalInt('publicPort', 1, 65535), $body->optionalString('name', 1, 60), $this->access->can('node.manage'));
        $this->record($user, 'service.port_opened', $service, $port);

        return $this->json($port->toArray($this->ports->host($service->getEnvironment()->getProject()->getNode())), 201);
    }

    #[Op('DELETE', '/services/{serviceId}/ports/{portId}', 'deleteServicePort', 'service.manage')]
    public function delete(string $serviceId, string $portId, #[CurrentUser] User $user): Response
    {
        $service = $this->service($serviceId);
        Environments::assertUsable($service->getEnvironment(), true);
        $port = $this->em->find(ServicePort::class, $portId);
        $port !== null && $port->getService()->getId() === $service->getId() || throw ProblemException::notFound('port.not_found');
        $this->ports->remove($port);
        $this->record($user, 'service.port_closed', $service, $port);

        return new Response(status: 204);
    }

    private function service(string $serviceId): Service
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->isDatabase() && throw new ProblemException(422, 'port.service_invalid');

        return $service;
    }

    private function record(User $user, string $action, Service $service, ServicePort $port): void
    {
        $this->audit->record($user->getEmail(), $action, $service->getId(), [
            'environmentId' => $service->getEnvironment()->getId(),
            'projectId' => $service->projectId(),
            'protocol' => $port->getProtocol(),
            'publicPort' => $port->getPublicPort(),
            'targetPort' => $port->getTargetPort(),
        ], $service->getEnvironment()->getSubscription());
    }
}
