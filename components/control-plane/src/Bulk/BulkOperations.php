<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\Body;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Diagnosis\Diagnoser;
use App\Entity\Job;
use App\Entity\User;
use App\Entity\Wire;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Bulk actions (contracts/software-and-bulk.md section 2): ids or filter, plan with a hash, confirmation, one parent job (`bulk.run`, no worker: it stays `running`
 * while its children work) and one child job per item. Items are staggered: every `concurrency` items start `STAGGER_SECONDS` after the previous group.
 * The state of the operation is derived from its children, never kept twice; `sync` closes the parent once every child has ended.
 */
final class BulkOperations
{
    public const MAX_ITEMS = 200;
    public const PER_MINUTE = 10;
    public const CONCURRENT = 3;
    public const STAGGER_SECONDS = 5;
    public const TYPE = 'bulk.run';

    /** @var array<string, BulkHandler> */
    private array $handlers = [];

    /** @param iterable<BulkHandler> $handlers */
    public function __construct(
        #[AutowireIterator('nexus.bulk_handler')] iterable $handlers,
        private readonly EntityManagerInterface $em,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly ClockInterface $clock,
    ) {
        foreach ($handlers as $handler) {
            $this->handlers[$handler->resource()] = $handler;
        }
    }

    public function handler(string $resource): BulkHandler
    {
        return $this->handlers[$resource] ?? throw ProblemException::notFound('bulk.resource_not_found');
    }

    // ───────── plan ─────────

    /** @return array<string, mixed> `BulkPlan` */
    public function plan(User $user, string $resource, Request $request): array
    {
        $input = $this->input($user, $resource, $request);
        $handler = $this->handler($resource);
        $items = $this->evaluate($user, $handler, $input['action'], $input['ids'], $input['params'], $request);
        $wouldChange = count(array_filter($items, static fn (array $i) => $i['outcome'] === 'would_change'));
        $totals = self::planTotals($items);
        $plan = new Plan('bulk.'.$resource.'.'.$input['action'], [['plan.bulk_summary', ['action' => $input['action']] + $totals], ...$handler->steps($input['action'], $input['params'], $wouldChange)]);

        return $plan->toArray() + [
            'resource' => $resource,
            'planHash' => self::hash($resource, $input['action'], $input['params'], $items),
            'totals' => $totals,
            'items' => $items,
            'maxBatch' => self::MAX_ITEMS,
        ];
    }

    // ───────── confirm ─────────

    /** `202`: the parent job; the same one again for a repeated `idempotencyKey` */
    public function start(User $user, string $resource, Request $request, ?string $retryOf = null): Job
    {
        $body = Body::from($request);
        $input = $this->input($user, $resource, $request);
        $key = $body->optionalString('idempotencyKey', 1, 64);
        if ($key !== null && ($again = $this->byKey($user, $key)) !== null) {
            return $again;
        }
        $handler = $this->handler($resource);
        $items = $this->evaluate($user, $handler, $input['action'], $input['ids'], $input['params'], $request);
        $given = $body->optionalString('planHash', 64, 64) ?? throw ProblemException::invalid('planHash', 'required with confirm');
        hash_equals(self::hash($resource, $input['action'], $input['params'], $items), $given) || throw ProblemException::conflict('bulk.plan_changed');
        $change = array_values(array_filter($items, static fn (array $i) => $i['outcome'] === 'would_change'));
        $change === [] && throw ProblemException::conflict('bulk.nothing_to_do');
        $this->assertLimits($user);

        $onError = $body->optionalString('onError', 1, 10) ?? 'continue';
        in_array($onError, ['continue', 'stop'], true) || throw ProblemException::invalid('onError', 'continue or stop');
        $concurrency = $body->optionalInt('concurrency', 1, 10) ?? 5;
        $payload = ['resource' => $resource, 'action' => $input['action'], 'params' => $input['params'], 'onError' => $onError, 'concurrency' => $concurrency, 'retryOf' => $retryOf, 'idempotencyKey' => $key,
            'items' => array_map(static fn (array $i) => ['id' => $i['id'], 'name' => $i['name'], 'outcome' => $i['outcome'], 'reason' => $i['reason'], 'preview' => (array) ($i['preview'] ?? [])], $items)];
        $parent = $this->jobs->track(self::TYPE, $user, 'bulk:'.$resource.'.'.$input['action'], $payload, null, ['type' => 'bulk', 'id' => $resource]);
        $this->audit->record($user->getEmail(), 'bulk.started', $resource.'.'.$input['action'], ['bulkId' => $parent->getId(), 'items' => count($change), 'skipped' => count($items) - count($change), 'retryOf' => $retryOf]);

        $results = [];
        $failedBefore = false;
        foreach ($change as $i => $item) {
            if ($onError === 'stop' && $failedBefore) {
                $results[$item['id']] = ['status' => 'canceled'];
                continue;
            }
            $delay = $handler->startDelay($input['params']) + intdiv($i, $concurrency) * self::STAGGER_SECONDS;
            try {
                $job = $this->jobs->asChildOf($parent->getId(), $delay, fn () => $handler->execute($user, $input['action'], $item['id'], $input['params'], $request));
                $results[$item['id']] = $job === null ? ['status' => 'succeeded'] : ['jobId' => $job->getId()];
                $job !== null && $job->getStatus() === 'failed' && $failedBefore = true; // synchronous transport and fast failures
            } catch (ProblemException $e) { // the single action refused only now (state changed since the plan)
                $results[$item['id']] = ['status' => 'failed', 'error' => ['code' => $e->errorCode, 'params' => $e->params]];
                $failedBefore = true;
            }
            $parent->setResult(['items' => $results, 'canceled' => false]);
            $this->em->flush();
        }
        $parent->setResult(['items' => $results, 'canceled' => false]);
        $this->em->flush();
        $this->sync($parent);

        return $parent;
    }

    // ───────── state ─────────

    /** Closes the parent job when every child has ended; safe to call at any time. */
    public function sync(Job $parent): void
    {
        if ($parent->isFinished()) {
            return;
        }
        $items = $this->itemResults($parent);
        $open = count(array_filter($items, static fn (array $i) => in_array($i['status'], ['queued', 'running'], true)));
        $result = $parent->getResult() ?? ['items' => [], 'canceled' => false];
        if ($open > 0) {
            return;
        }
        $count = static fn (string $status) => count(array_filter($items, static fn (array $i) => $i['status'] === $status));
        $failed = $count('failed');
        if ($failed > 0) {
            $parent->fail($count('succeeded') > 0 ? 'bulk.partial' : 'bulk.failed', ['failed' => $failed, 'succeeded' => $count('succeeded')]);
        } elseif (($result['canceled'] ?? false) === true || $count('canceled') > 0) {
            $parent->fail('bulk.canceled', []);
        } else {
            $parent->succeed($result);
        }
        $handler = $this->handlers[$parent->getPayload()['resource']] ?? null;
        $handler instanceof BulkObserver && $handler->finished($parent, $items);
        $this->em->flush();
    }

    /** @return int operations closed (the timer calls this) */
    public function syncOpen(): int
    {
        $closed = 0;
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => self::TYPE, 'status' => 'running']) as $parent) {
            $this->sync($parent);
            $parent->isFinished() && ++$closed;
        }

        return $closed;
    }

    public function find(User $user, string $id): Job
    {
        $parent = $this->em->find(Job::class, $id);
        $parent !== null && $parent->getType() === self::TYPE && ($user->grants()->operator || $parent->getActorUserId() === $user->getId()) || throw ProblemException::notFound('bulk.not_found');
        $this->sync($parent);

        return $parent;
    }

    /** @return array<string, mixed> `BulkOperation` */
    public function operation(Job $parent, bool $withItems): array
    {
        $payload = $parent->getPayload();
        $items = $this->itemResults($parent);
        $count = static fn (string $status) => count(array_filter($items, static fn (array $i) => $i['status'] === $status));
        $totals = ['total' => count($items), 'queued' => $count('queued'), 'running' => $count('running'), 'succeeded' => $count('succeeded'), 'failed' => $count('failed'), 'skipped' => $count('skipped'), 'canceled' => $count('canceled')];
        $canceled = ($parent->getResult()['canceled'] ?? false) === true;
        $status = match (true) {
            $parent->isFinished() && $canceled => 'canceled',
            $parent->getStatus() === 'succeeded' => 'succeeded',
            $parent->getStatus() === 'failed' => $totals['succeeded'] > 0 && $totals['failed'] > 0 ? 'partial' : ($totals['canceled'] > 0 && $totals['failed'] === 0 ? 'canceled' : 'failed'),
            $totals['running'] > 0 || $totals['succeeded'] + $totals['failed'] > 0 => 'running',
            default => 'queued',
        };
        $initiator = $parent->getActorUserId() === null ? null : $this->em->find(User::class, $parent->getActorUserId());

        return [
            'id' => $parent->getId(), 'resource' => $payload['resource'], 'action' => $payload['action'], 'status' => $status,
            'initiatedBy' => ['userId' => $parent->getActorUserId() ?? '', 'name' => $initiator?->getName() ?? $parent->getActor()],
            'customerId' => $parent->getCustomerId(), 'totals' => $totals, 'onError' => $payload['onError'], 'concurrency' => $payload['concurrency'], 'retryOf' => $payload['retryOf'] ?? null,
            'createdAt' => Wire::iso($parent->getCreatedAt()), 'startedAt' => Wire::iso($parent->getCreatedAt()), 'finishedAt' => Wire::iso($parent->getFinishedAt()),
        ] + ($withItems ? ['items' => array_map(static fn (array $i) => array_diff_key($i, ['_job' => 1]), $items)] : []);
    }

    public function cancel(User $user, Job $parent): Job
    {
        $this->sync($parent);
        $parent->isFinished() && throw ProblemException::conflict('bulk.not_cancelable');
        $result = $parent->getResult() ?? ['items' => []];
        $result['canceled'] = true;
        $parent->setResult($result);
        foreach ($this->children($parent) as $child) {
            $child->getStatus() === 'queued' && $child->fail('bulk.canceled', []); // not started yet: nothing is destroyed
        }
        $this->audit->record($user->getEmail(), 'bulk.canceled', $parent->getTarget(), ['bulkId' => $parent->getId()]);
        $this->em->flush();
        $this->sync($parent);

        return $parent;
    }

    public function retryFailed(User $user, Request $request, Job $parent): Job
    {
        $this->sync($parent);
        $failed = array_values(array_filter($this->itemResults($parent), static fn (array $i) => $i['status'] === 'failed'));
        $failed === [] && throw ProblemException::conflict('bulk.not_retryable');
        $payload = $parent->getPayload();
        $body = ['action' => $payload['action'], 'ids' => array_column($failed, 'id'), 'params' => $payload['params'] === [] ? new \stdClass() : $payload['params'], 'onError' => $payload['onError'], 'concurrency' => $payload['concurrency'], 'confirm' => true];
        $inner = Request::create($request->getPathInfo(), 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $inner->attributes->add($request->attributes->all());
        // the plan hash of the new set is computed here: rights and state are checked anew, an item that no longer fits becomes `skipped`
        $handler = $this->handler($payload['resource']);
        $items = $this->evaluate($user, $handler, $payload['action'], array_column($failed, 'id'), $payload['params'], $inner);
        $body['planHash'] = self::hash($payload['resource'], $payload['action'], $payload['params'], $items);
        $inner = Request::create($request->getPathInfo(), 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $inner->attributes->add($request->attributes->all());

        return $this->start($user, $payload['resource'], $inner, $parent->getId());
    }

    /** @return list<Job> the operations the user may see, newest first */
    public function visible(User $user, ?string $resource, ?string $status): array
    {
        $qb = $this->em->createQueryBuilder()->select('j')->from(Job::class, 'j')->where('j.type = :t')->setParameter('t', self::TYPE)->orderBy('j.createdAt', 'DESC');
        $user->grants()->operator || $qb->andWhere('j.actorUserId = :u')->setParameter('u', $user->getId());
        $out = [];
        foreach ($qb->getQuery()->getResult() as $parent) {
            $this->sync($parent);
            $op = $this->operation($parent, false);
            ($resource === null || $op['resource'] === $resource) && ($status === null || $op['status'] === $status) && $out[] = [$parent, $op];
        }

        return $out;
    }

    // ───────── internals ─────────

    /** @return array{action: string, ids: list<string>, params: array<string, mixed>} */
    private function input(User $user, string $resource, Request $request): array
    {
        $body = Body::from($request);
        $handler = $this->handler($resource);
        $action = $body->string('action', 1, 40);
        isset($handler->actions()[$action]) || throw new ProblemException(422, 'bulk.action_not_allowed', ['action' => $action]);
        $has = $body->has('ids');
        $has === $body->has('filter') && throw ProblemException::invalid('ids', 'exactly one of ids or filter');
        if ($has) {
            $ids = $body->optionalList('ids', 1, self::MAX_ITEMS) ?? [];
            $ids = array_values(array_unique(array_map(static fn ($i) => is_string($i) && $i !== '' ? $i : throw ProblemException::invalid('ids', 'list of ids'), $ids)));
        } else {
            $ids = $handler->resolve($user, $body->object('filter'));
            count($ids) > self::MAX_ITEMS && throw new ProblemException(422, 'bulk.too_many', ['max' => self::MAX_ITEMS]);
            $ids === [] && throw ProblemException::conflict('bulk.nothing_to_do');
        }

        return ['action' => $action, 'ids' => $ids, 'params' => $handler->validate($action, $body->optionalObject('params') ?? [])];
    }

    /**
     * @param list<string>         $ids
     * @param array<string, mixed> $params
     *
     * @return list<array<string, mixed>> `BulkPlanItem`
     */
    private function evaluate(User $user, BulkHandler $handler, string $action, array $ids, array $params, Request $request): array
    {
        $items = [];
        foreach ($ids as $id) {
            try {
                $info = $handler->inspect($user, $action, $id, $params, $request);
                $items[] = ['id' => $id, 'name' => $info['name'], 'outcome' => 'would_change', 'reason' => null, 'preview' => (object) ($info['preview'] ?? []), 'warnings' => $info['warnings'] ?? []];
            } catch (ProblemException $e) {
                $items[] = ['id' => $id, 'name' => $id, 'outcome' => $e->status === 403 ? 'forbidden' : 'skipped', 'reason' => ['code' => $e->errorCode, 'params' => (object) $e->params]];
            }
        }

        return $items;
    }

    /** @param array<string, mixed> $params @param list<array<string, mixed>> $items */
    private static function hash(string $resource, string $action, array $params, array $items): string
    {
        return hash('sha256', json_encode([$resource, $action, $params, array_map(static fn (array $i) => [$i['id'], $i['outcome']], $items)], JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $items @return array{total: int, wouldChange: int, skipped: int, forbidden: int} */
    private static function planTotals(array $items): array
    {
        $count = static fn (string $o) => count(array_filter($items, static fn (array $i) => $i['outcome'] === $o));

        return ['total' => count($items), 'wouldChange' => $count('would_change'), 'skipped' => $count('skipped'), 'forbidden' => $count('forbidden')];
    }

    /** @return list<Job> */
    private function children(Job $parent): array
    {
        return $this->em->getRepository(Job::class)->findBy(['parentJobId' => $parent->getId()]);
    }

    /** @return list<array<string, mixed>> `BulkItemResult` of every planned item, in plan order */
    private function itemResults(Job $parent): array
    {
        $payload = $parent->getPayload();
        $results = $parent->getResult()['items'] ?? [];
        $canceled = ($parent->getResult()['canceled'] ?? false) === true;
        $out = [];
        foreach ($payload['items'] as $item) {
            $base = ['id' => $item['id'], 'name' => $item['name'], 'jobId' => null, 'error' => null, 'diagnosis' => null, 'finishedAt' => null];
            if ($item['outcome'] !== 'would_change') {
                $out[] = ['status' => 'skipped', 'error' => $item['reason']] + $base;
                continue;
            }
            $r = $results[$item['id']] ?? null;
            if ($r === null) {
                $out[] = ['status' => $canceled ? 'canceled' : 'queued'] + $base; // not started yet
                continue;
            }
            if (isset($r['jobId'])) {
                $job = $this->em->find(Job::class, $r['jobId']);
                $out[] = $job === null ? ['status' => 'failed', 'jobId' => $r['jobId'], 'error' => ['code' => 'job.not_found', 'params' => new \stdClass()]] + $base : $this->ofJob($job, $base);
                continue;
            }
            $out[] = ['status' => $r['status'], 'error' => $r['error'] ?? null] + $base;
        }

        return $out;
    }

    /** @param array<string, mixed> $base @return array<string, mixed> */
    private function ofJob(Job $job, array $base): array
    {
        $status = match (true) {
            $job->getStatus() === 'failed' && $job->getErrorCode() === 'bulk.canceled' => 'canceled',
            default => $job->getStatus(),
        };
        $failed = $status === 'failed';

        return [
            'status' => $status, 'jobId' => $job->getId(), 'finishedAt' => Wire::iso($job->getFinishedAt()),
            'error' => $failed ? ['code' => $job->getErrorCode() ?? 'internal.error', 'params' => Wire::object($job->getErrorParams())] : null,
            'diagnosis' => $failed && $job->getErrorCode() !== null ? Diagnoser::diagnose($job->getErrorCode(), $job->getErrorParams(), [], array_filter(array_intersect_key($job->getPayload(), array_flip(['serviceId', 'environmentId', 'domainId'])), 'is_string')) : null,
        ] + $base;
    }

    private function byKey(User $user, string $key): ?Job
    {
        $since = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-24 hours');
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => self::TYPE, 'actorUserId' => $user->getId()]) as $parent) {
            if ($parent->getCreatedAt() >= $since && ($parent->getPayload()['idempotencyKey'] ?? null) === $key) {
                return $parent;
            }
        }

        return null;
    }

    private function assertLimits(User $user): void
    {
        $since = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-1 minute');
        $recent = 0;
        $running = 0;
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => self::TYPE, 'actorUserId' => $user->getId()]) as $parent) {
            $parent->getCreatedAt() >= $since && ++$recent;
            if (!$parent->isFinished()) {
                $this->sync($parent);
                $parent->isFinished() || ++$running;
            }
        }
        $recent >= self::PER_MINUTE && throw new ProblemException(429, 'bulk.rate_limited', ['perMinute' => self::PER_MINUTE]);
        $running >= self::CONCURRENT && throw ProblemException::conflict('bulk.limit_reached', ['max' => self::CONCURRENT]);
    }
}
