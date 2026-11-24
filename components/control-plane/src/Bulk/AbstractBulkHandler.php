<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Shared parts of the handlers: params that must match the action, the job behind an `202` answer, list filters. */
abstract class AbstractBulkHandler implements BulkHandler
{
    public function __construct(protected readonly EntityManagerInterface $em, protected readonly BulkCall $call)
    {
    }

    /** @return array<string, list<string>> action => allowed parameter names (all required unless listed in `optional()`) */
    abstract protected function params(): array;

    /** @return array<string, list<string>> action => optional parameter names */
    protected function optional(): array
    {
        return [];
    }

    public function validate(string $action, array $params): array
    {
        $allowed = $this->params()[$action] ?? [];
        $extra = array_diff(array_keys($params), $allowed);
        $extra === [] || throw ProblemException::invalid((string) reset($extra), 'not a parameter of '.$action);
        foreach (array_diff($allowed, $this->optional()[$action] ?? []) as $name) {
            isset($params[$name]) || throw ProblemException::invalid($name, 'required for '.$action);
        }
        ksort($params);

        return $params;
    }

    /** The job an `accepted` answer carries */
    protected function jobOf(JsonResponse $response): Job
    {
        $id = json_decode((string) $response->getContent(), true)['id'] ?? null;

        return is_string($id) ? ($this->em->find(Job::class, $id) ?? throw new \LogicException('job '.$id.' vanished')) : throw new \LogicException('answer without a job');
    }

    /** @return array<string, mixed> */
    protected function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true) ?? [];
    }

    /** Dry run through the plan of the single action (`confirm` is left out): `[steps => n]` as preview */
    protected function planned(JsonResponse $response): array
    {
        $plan = $this->decode($response);

        return ['preview' => ['steps' => count($plan['steps'] ?? [])], 'warnings' => array_values(array_filter(array_map(static fn (array $s) => str_starts_with($s['key'], 'php.warning') ? ['key' => $s['key'], 'params' => $s['params']] : null, $plan['steps'] ?? [])))];
    }

    /** @return list<string> ids (at most 201 so that the caller can tell "too many") */
    protected function ids(QueryBuilder $qb, string $alias): array
    {
        $rows = $qb->select("{$alias}.id")->setMaxResults(BulkOperations::MAX_ITEMS + 1)->getQuery()->getSingleColumnResult();

        return array_map('strval', $rows);
    }

    /** @param array<string, mixed> $filter */
    protected static function text(array $filter, string $key): ?string
    {
        $v = $filter[$key] ?? null;

        return is_string($v) && $v !== '' ? $v : null;
    }

    /** The body of the synthetic request of the single action, with or without confirmation */
    protected function run(Request $base, string $capability, array $body, \Closure $action): mixed
    {
        return $this->call->run($base, $capability, $body, $action);
    }

    public function startDelay(array $params): int
    {
        return 0;
    }

    public function steps(string $action, array $params, int $count): array
    {
        return [['plan.bulk_parallel', ['concurrency' => 5]], 'plan.bulk_each_checked'];
    }

    abstract public function inspect(User $user, string $action, string $id, array $params, Request $base): array;
}
