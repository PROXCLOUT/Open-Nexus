<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\EnvVar;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ServiceController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly ServiceCreator $creator,
        private readonly EnvStore $env,
        private readonly Cells $cells,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/subscriptions/{subscriptionId}/services', 'listServices', 'service.read')]
    public function list(string $subscriptionId, Request $request): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $qb = $this->em->createQueryBuilder()->select('s')->from(Service::class, 's')->where('s.subscription = :sub')->setParameter('sub', $subscription);
        foreach (['kind', 'status'] as $filter) {
            if (is_string($value = $request->query->get($filter))) {
                $qb->andWhere("s.{$filter} = :{$filter}")->setParameter($filter, $value);
            }
        }

        return $this->json(Page::from($request)->query($qb, 's', ['s.name'], ['name' => 's.name', 'kind' => 's.kind', 'status' => 's.status', 'createdAt' => 's.createdAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/subscriptions/{subscriptionId}/services', 'createService', 'service.manage')]
    public function create(string $subscriptionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->access->load(Subscription::class, $subscriptionId);
        $this->assertActive($subscription);
        $body = Body::from($request);
        $name = $body->string('name', 2, 41);

        return $this->accepted($this->creator->create($subscription, $name, ServiceSpec::parse($body, $name), $user));
    }

    #[Op('GET', '/services/{serviceId}', 'getService', 'service.read')]
    public function show(string $serviceId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Service::class, $serviceId)));
    }

    #[Op('PATCH', '/services/{serviceId}', 'updateService', 'service.manage')]
    public function update(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $body = Body::from($request);
        $body->has('kind') && $body->string('kind') !== $service->getKind() && throw ProblemException::invalid('kind', 'immutable');
        $spec = ServiceSpec::update($service, $body);
        if ($spec !== $service->getSpec()) {
            $service->setSpec($spec);
            $service->markPendingRedeploy();
        }
        $this->em->flush();

        return $this->json($this->view($service));
    }

    #[Op('DELETE', '/services/{serviceId}', 'deleteService', 'service.manage')]
    public function delete(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->getStatus() === 'deleting' && throw ProblemException::conflict('service.not_running');
        $this->assertActive($service->getSubscription());

        return $this->planOrJob(
            $request,
            new Plan('service.delete', ['plan.backup_before', ['plan.delete_service', ['name' => $service->getName()]]], true),
            function () use ($service, $user) {
                $service->setStatus('deleting');
                $this->em->flush();

                return $this->job('service.delete', $user, $service);
            },
        );
    }

    #[Op('POST', '/services/{serviceId}/start', 'startService', 'service.control')]
    public function start(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->control($serviceId, 'service.start', $user);
    }

    #[Op('POST', '/services/{serviceId}/stop', 'stopService', 'service.control')]
    public function stop(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->control($serviceId, 'service.stop', $user);
    }

    #[Op('POST', '/services/{serviceId}/restart', 'restartService', 'service.control')]
    public function restart(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->control($serviceId, 'service.restart', $user);
    }

    /** Live probe via `workload.status`; an unreachable node is reported as `unknown`, not as an error. */
    #[Op('GET', '/services/{serviceId}/health', 'getServiceHealth', 'service.read')]
    public function health(string $serviceId): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        if ($service->getSubscription()->isActive() && !in_array($service->getStatus(), ['provisioning', 'deleting'], true)) {
            $service->recordHealth($this->probe($service));
            $this->em->flush();
        }

        return $this->json($service->healthArray());
    }

    #[Op('GET', '/services/{serviceId}/logs', 'getServiceLogs', 'service.logs')]
    public function logs(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        if (in_array($service->getStatus(), ['provisioning', 'deleting'], true) || $service->getSubscription()->getStatus() === 'provisioning') {
            throw ProblemException::conflict('service.not_running');
        }
        $lines = (int) $request->query->get('lines', 200);
        ($lines >= 1 && $lines <= 1000) || throw ProblemException::invalid('lines', 'integer 1-1000');

        $result = $this->cells->call($service->getSubscription(), 'workload.logs', ['service' => $service->getName(), 'lines' => $lines]);

        return $this->json(['items' => $result['lines'] ?? [], 'truncated' => count($result['lines'] ?? []) >= $lines]);
    }

    #[Op('GET', '/services/{serviceId}/env', 'listServiceEnv', 'service.env.read')]
    public function listEnv(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $qb = $this->em->createQueryBuilder()->select('e')->from(EnvVar::class, 'e')->where('e.service = :s')->setParameter('s', $service);

        return $this->json(Page::from($request)->query($qb, 'e', ['e.name'], ['key' => 'e.name'], 'key', static fn (EnvVar $e) => $e->toArray()));
    }

    #[Op('PATCH', '/services/{serviceId}/env', 'patchServiceEnv', 'service.env.write')]
    public function patchEnv(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $body = Body::from($request);
        $set = [];
        foreach ($body->optionalList('set', 0, 200) ?? [] as $i => $item) {
            $item = is_array($item) ? Body::of($item) : throw ProblemException::invalid("set.{$i}", 'object');
            $key = $item->string('key', 1, 128);
            preg_match(EnvStore::KEY_PATTERN, $key) === 1 || throw ProblemException::invalid("set.{$i}.key", EnvStore::KEY_PATTERN);
            $set[] = ['key' => $key, 'value' => $item->string('value', 0, 8192), 'secret' => $item->optionalBool('secret') ?? false];
        }
        $unset = array_map(static fn ($k) => is_string($k) ? $k : throw ProblemException::invalid('unset', 'list of keys'), $body->optionalList('unset', 0, 200) ?? []);

        $changed = $this->env->patch($service, $set, $unset);

        return $this->json(['restartRequired' => $changed !== [], 'changed' => $changed]);
    }

    #[Op('POST', '/services/{serviceId}/database/rotate-password', 'rotateDatabasePassword', 'service.manage')]
    public function rotatePassword(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->isDatabase() || throw ProblemException::conflict('service.kind_invalid');
        $this->assertActive($service->getSubscription());
        $connected = count(array_filter($this->em->getRepository(Service::class)->findBy(['subscription' => $service->getSubscription()]), static fn (Service $s) => !$s->isDatabase() && $s->getStatus() === 'online'));

        return $this->planOrJob(
            $request,
            new Plan('database.rotate_password', [['plan.rotate_db_password', ['name' => $service->getName()]], ['plan.restart_connected_services', ['count' => $connected]]]),
            fn () => $this->job('database.rotate_password', $user, $service),
        );
    }

    private function control(string $serviceId, string $type, User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $this->assertActive($service->getSubscription());
        in_array($service->getStatus(), ['provisioning', 'deleting'], true) && throw ProblemException::conflict('service.not_running');

        return $this->accepted($this->job($type, $user, $service));
    }

    private function job(string $type, User $user, Service $service): Job
    {
        return $this->jobs->enqueue($type, $user, $service->getSubscription()->getSlug().'/'.$service->getName(), ['serviceId' => $service->getId()], $service, ['type' => 'service', 'id' => $service->getId()]);
    }

    /** @throws ProblemException 409 subscription.not_ready|subscription.suspended */
    private function assertActive(Subscription $subscription): void
    {
        $subscription->isActive() || throw ProblemException::conflict($subscription->isSuspended() ? 'subscription.suspended' : 'subscription.not_ready');
    }

    /** @return array<string, mixed>|null null = nexusd did not answer */
    private function probe(Service $service): ?array
    {
        try {
            $status = $this->cells->call($service->getSubscription(), 'workload.status', ['service' => $service->getName()]);
        } catch (NexusdException) {
            return null;
        }
        $health = $status['health'] ?? 'unknown';
        $state = $status['state'] ?? null;

        return [
            'status' => $health === 'healthy' ? 'healthy' : ($health === 'unhealthy' || $state === 'failed' ? 'unhealthy' : 'unknown'),
            'state' => $state,
            'restarts' => $status['restarts'] ?? null,
            'checks' => [['name' => 'workload', 'ok' => $health === 'healthy', 'detail' => (string) $state]],
        ];
    }

    /** @return array<string, mixed> */
    private function view(Service $service): array
    {
        return $service->toArray($this->access->permissions($service, ['service.']), $this->primaryUrl($service));
    }

    /** A verified customer domain wins over the platform address */
    private function primaryUrl(Service $service): ?string
    {
        $domains = array_filter($this->em->getRepository(Domain::class)->findBy(['service' => $service], ['createdAt' => 'ASC']), static fn (Domain $d) => $d->isVerified());
        usort($domains, static fn (Domain $a, Domain $b) => $a->isPlatform() <=> $b->isPlatform());

        return $domains === [] ? null : 'https://'.$domains[0]->getHostname();
    }
}
