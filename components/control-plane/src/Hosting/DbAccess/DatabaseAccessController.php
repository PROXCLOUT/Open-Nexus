<?php

declare(strict_types=1);

namespace App\Hosting\DbAccess;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Job\JobQueue;
use App\Project\Environments;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * "Zugriff von außen" of a database service (ADR-0024). Databases are reachable locally only; this is the customer's switch for the
 * case an operator allowed external access for the subscription. Enabling needs a source allowlist and goes through plan and confirm.
 */
final class DatabaseAccessController extends ApiController
{
    public function __construct(private readonly Access $access, private readonly ExternalDatabaseAccess $external, private readonly JobQueue $jobs)
    {
    }

    #[Op('GET', '/services/{serviceId}/database/external-access', 'getDatabaseExternalAccess', 'service.read')]
    public function show(string $serviceId): JsonResponse
    {
        return $this->json($this->external->view($this->database($serviceId)));
    }

    #[Op('PUT', '/services/{serviceId}/database/external-access', 'setDatabaseExternalAccess', 'service.manage')]
    public function set(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->database($serviceId);
        Environments::assertUsable($service->getEnvironment());
        $subscription = $service->getEnvironment()->getSubscription();
        $body = Body::from($request);
        $enable = $body->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'boolean');
        $sources = [];
        if ($enable) {
            // switching it OFF is always possible; switching it ON needs the permission of the operator for this subscription
            $this->external->allowed($subscription) || throw new ProblemException(403, 'feature.disabled_for_subscription', ['feature' => 'externalDatabase']);
            $service->getStatus() === 'online' || throw ProblemException::conflict('service.not_running');
            $sources = $this->external->validateSources($body->optionalList('sources', 0, ExternalDatabaseAccess::MAX_SOURCES + 1) ?? [], $this->external->anySourceAllowed($subscription));
        }
        $plan = $enable
            ? new Plan('database.external_access.enable', [['plan.db_external_enable', ['name' => $service->getName(), 'sources' => implode(', ', $sources)]], 'plan.db_external_tls', ['plan.db_restart', ['name' => $service->getName()]]])
            : new Plan('database.external_access.disable', [['plan.db_external_disable', ['name' => $service->getName()]], ['plan.db_restart', ['name' => $service->getName()]]]);

        return $this->planOrJob($request, $plan, fn () => $this->job($user, $service, $enable, $sources));
    }

    private function database(string $serviceId): Service
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->isDatabase() || throw ProblemException::conflict('service.kind_invalid');

        return $service;
    }

    /** @param list<string> $sources */
    private function job(User $user, Service $service, bool $enable, array $sources): Job
    {
        return $this->jobs->enqueue('database.external_access', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['serviceId' => $service->getId(), 'enabled' => $enable, 'sources' => $sources], $service, ['type' => 'service', 'id' => $service->getId()]);
    }
}
