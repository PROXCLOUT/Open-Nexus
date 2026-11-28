<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\EnvironmentVar;
use App\Entity\Service;
use App\Entity\User;
use App\Job\JobQueue;
use App\Project\Environments;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Variables shared by all services of an environment (Umgebung › Variablen) and the effective environment of a service.
 * Changes are a plan first (which services restart), then a job that restarts them with the new environment (`workload.restart` + `env`).
 */
final class EnvironmentEnvController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly EnvStore $env,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/environments/{environmentId}/variables', 'listEnvironmentVariables', 'service.env.read')]
    public function list(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $qb = $this->em->createQueryBuilder()->select('e')->from(EnvironmentVar::class, 'e')->where('e.environment = :env')->setParameter('env', $environment);

        return $this->json(Page::from($request)->query($qb, 'e', ['e.name'], ['key' => 'e.name'], 'key', static fn (EnvironmentVar $e) => $e->toArray()));
    }

    #[Op('PATCH', '/environments/{environmentId}/variables', 'patchEnvironmentVariables', 'service.env.write')]
    public function patch(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $body = Body::from($request);
        $unknown = array_diff(array_keys($body->all()), ['set', 'unset', 'confirm']);
        $unknown === [] || throw ProblemException::invalid((string) array_values($unknown)[0], 'unknown field');

        $set = [];
        foreach ($body->optionalList('set', 0, 200) ?? [] as $i => $item) {
            $item = is_array($item) ? Body::of($item) : throw ProblemException::invalid("set.{$i}", 'object');
            $key = $item->string('key', 1, 128);
            preg_match(EnvStore::ENVIRONMENT_KEY_PATTERN, $key) === 1 || throw ProblemException::invalid("set.{$i}.key", EnvStore::ENVIRONMENT_KEY_PATTERN);
            ($reason = EnvStore::reservedReason($key)) === null || throw ProblemException::invalid("set.{$i}.key", $reason);
            isset($set[$key]) && throw ProblemException::invalid("set.{$i}.key", 'duplicate');
            $set[$key] = ['key' => $key, 'value' => $item->string('value', 0, 8192), 'secret' => $item->optionalBool('secret') ?? false];
        }
        $unset = array_values(array_unique(array_map(static fn ($k) => is_string($k) ? $k : throw ProblemException::invalid('unset', 'list of keys'), $body->optionalList('unset', 0, 200) ?? [])));
        array_intersect(array_keys($set), $unset) === [] || throw ProblemException::invalid('unset', 'a key cannot be set and removed at once');
        $set === [] && $unset === [] && throw ProblemException::invalid('set', 'at least one change');

        $keys = $this->env->environmentChanged($environment, array_values($set), $unset);
        $keys === [] && throw ProblemException::conflict('env.no_change');
        $affected = $this->env->affected($environment, $keys);
        $restarting = array_values(array_filter($affected, static fn (Service $s) => $s->getStatus() === 'online'));

        if (!$body->confirmed()) {
            $steps = [['plan.environment_env_apply', ['count' => count($keys), 'keys' => implode(', ', $keys)]]];
            foreach ($restarting as $service) {
                $steps[] = ['plan.environment_env_restart', ['name' => $service->getName()]];
            }
            $restarting === [] && $steps[] = 'plan.environment_env_no_restart';

            return $this->json((new Plan('environment.env_apply', $steps))->toArray() + [
                'changed' => $keys,
                'services' => array_map(static fn (Service $s) => ['id' => $s->getId(), 'name' => $s->getName(), 'status' => $s->getStatus(), 'restart' => $s->getStatus() === 'online'], $affected),
            ]);
        }

        $this->env->environmentPatch($environment, array_values($set), $unset);
        foreach ($affected as $service) {
            $service->setEnvDirty(true); // a stopped service takes the values when it starts
        }
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('environment.env_apply', $user, $environment->cellId(), ['environmentId' => $environment->getId(), 'serviceIds' => array_map(static fn (Service $s) => $s->getId(), $restarting)], $environment, ['type' => 'environment', 'id' => $environment->getId()]));
    }

    #[Op('GET', '/services/{serviceId}/env/effective', 'getServiceEffectiveEnv', 'service.env.read')]
    public function effective(string $serviceId): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);

        return $this->json(['items' => $this->env->effective($service)]);
    }
}
