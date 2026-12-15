<?php

declare(strict_types=1);

namespace App\Stack;

use App\Audit\Audit;
use App\Domain\DomainRouter;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Stack;
use App\Entity\StackRevision;
use App\Entity\StackVariable;
use App\Event\Events;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The work behind the jobs of a stack (ADR-0030 sections 2.3, 5 and 6): inspect the ref, deploy a revision (or roll back to one), start, stop and restart
 * the stack or one Compose service, delete the stack. nexusd does the real work (fetch, build, pull, switch, fall back); this class prepares what it
 * takes, keeps the records and turns every answer into a clear state of the panel.
 */
final class StackRunner
{
    /** A build runs longer than one call (140 s): the deploy asks again. 12 calls cover the build limit of 20 minutes. */
    public const BUILD_ATTEMPTS = 12;
    /** Seconds to wait before asking again (the build runs on at nexusd); tests replace the waiting */
    public const BACKOFF = [5, 10, 20, 30];
    /** Revisions kept as a rollback target (ADR-0030 section 6) */
    public const KEEP = 3;

    /** @var (\Closure(int): void)|null test hook: replaces `sleep()` of the backoff */
    public static ?\Closure $sleeper = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Cells $cells,
        private readonly StackVariables $variables,
        private readonly DomainRouter $router,
        private readonly Events $events,
        private readonly Audit $audit,
        private readonly JobLog $log,
    ) {
    }

    /**
     * "Ref prüfen": fetch the ref in a throw-away instance, check the file, remember the result. Changes nothing on the node that lasts.
     *
     * @return array<string, mixed> the stored inspection
     */
    public function inspect(Stack $stack, Job $job, ?string $ref): array
    {
        $concrete = StackRefs::concrete($stack->getRef(), $ref);
        try {
            $r = $this->log->step($job, 'inspect', 'stack.inspect', $concrete, fn () => $this->cells->call($stack->getEnvironment(), 'stack.inspect', ['stackId' => $stack->stackId(), 'repo' => $stack->getRepo(), 'ref' => $concrete], $job->step('stack.inspect')));
        } catch (NexusdException $e) {
            $this->refused($stack, $e);
            throw StackErrors::handles($e) ? StackErrors::failure($e, $stack) : $e;
        }
        $inspected = [
            'ref' => $concrete, 'commit' => (string) ($r['commit'] ?? ''), 'composeSha256' => (string) ($r['composeSha256'] ?? ''), 'compose' => $r['compose'] ?? null,
            'violations' => array_values($r['violations'] ?? []), 'images' => array_values($r['images'] ?? []), 'builds' => array_values($r['builds'] ?? []),
            'warnings' => array_values($r['warnings'] ?? []), 'at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $stack->setInspected($inspected);
        $stack->setConfig(StackModel::withDefaults($stack->getConfig(), $inspected['compose']));
        $stack->setDiagnosis(null);
        $this->em->flush();

        return ['commit' => $inspected['commit'], 'violations' => count($inspected['violations']), 'services' => count(StackModel::serviceNames($inspected['compose']))];
    }

    /** A new revision of the confirmed inspection, ready for the job. */
    public function newRevision(Stack $stack, string $actor, array $inspected): StackRevision
    {
        $config = $stack->getConfig();
        $config['refName'] = (string) $inspected['ref'];
        $config['required'] = array_map(static fn (array $r): string => $r['service'].'.'.$r['name'], StackModel::required($inspected['compose']));

        return $this->addRevision($stack, new StackRevision($stack, $this->nextNumber($stack), (string) $inspected['commit'], (string) $inspected['composeSha256'], $config, 'deploy', $actor, $stack->getVariablesVersion()));
    }

    /** A rollback is the deploy of an earlier revision: the same commit, Compose file and decisions (no build when nexusd still has the image). */
    public function rollbackRevision(Stack $stack, StackRevision $target, string $actor): StackRevision
    {
        return $this->addRevision($stack, new StackRevision($stack, $this->nextNumber($stack), $target->getCommit(), $target->getComposeSha256(), $target->getConfig(), 'rollback', $actor, $stack->getVariablesVersion()));
    }

    /** @return list<StackRevision> newest first */
    public function revisions(Stack $stack): array
    {
        return $this->em->getRepository(StackRevision::class)->findBy(['stack' => $stack], ['number' => 'DESC']);
    }

    /** The revisions one can roll back to: succeeded ones, the last three, without the one that runs now. @return list<StackRevision> */
    public function rollbackTargets(Stack $stack): array
    {
        $done = array_values(array_filter($this->revisions($stack), static fn (StackRevision $r): bool => $r->getStatus() === 'succeeded'));

        return array_values(array_filter(array_slice($done, 0, self::KEEP), static fn (StackRevision $r): bool => $r->getId() !== $stack->getCurrentRevisionId()));
    }

    /**
     * Deploys a revision. Idempotent: a finished revision is left alone. A new revision of the Compose file or the decisions replaces the running one
     * (stop, start, fall back on failure: nexusd, ADR-0030 section 6). A failed or rolled back revision ends the job as failed with the reason.
     *
     * @return array<string, mixed>
     */
    public function deploy(Stack $stack, StackRevision $revision, Job $job): array
    {
        if ($revision->isFinished()) {
            return ['revision' => $revision->getNumber(), 'status' => $revision->getStatus()];
        }
        $services = array_keys($revision->getConfig()['services'] ?? []);
        $missing = $this->missing($stack, $revision, $services);
        $missing === [] || throw new JobFailure('stack.variables_missing', ['variables' => implode(', ', $missing), 'count' => count($missing)]);

        $revision->start($job->getId());
        $stack->setStatus('deploying');
        $this->em->flush();

        $payload = $this->payload($stack, $revision, $this->variables->forDeploy($stack, $services));
        try {
            $result = $this->log->step($job, 'deploy', 'workload.deploy', $stack->stackId().' '.substr($revision->getCommit(), 0, 12), fn () => $this->deployCall($stack, $payload, $job));
        } catch (NexusdException $e) {
            $this->refused($stack, $e);
            throw StackErrors::handles($e) ? StackErrors::failure($e, $stack) : $e;
        }

        $reported = array_values(array_map(static fn (array $s): array => ['name' => (string) $s['name'], 'digest' => isset($s['digest']) ? (string) $s['digest'] : null, 'healthy' => (bool) ($s['healthy'] ?? false)], array_filter($result['services'] ?? [], 'is_array')));
        if (($result['outcome'] ?? 'switched') !== 'switched' || ($result['verified'] ?? true) !== true) {
            $revision->finish('rolled_back', $reported);
            $this->em->flush();
            // nexusd put the old revision back: the stack runs on as before (without a revision before: nothing runs)
            throw new JobFailure('stack.rolled_back', ['restarts' => (int) ($result['restarts'] ?? 0), 'unhealthy' => implode(', ', array_map(static fn (array $s): string => $s['name'], array_filter($reported, static fn (array $s): bool => !$s['healthy'])))]);
        }

        $revision->finish('succeeded', $reported);
        $config = $revision->getConfig();
        unset($config['refName'], $config['required']);
        $stack->setConfig($config);
        $stack->setCurrentRevisionId($revision->getId());
        $stack->setStatus('online');
        $stack->setDiagnosis(null);
        $stack->setEnvDirty($stack->getVariablesVersion() !== $revision->getVariablesVersion());
        $this->em->flush();
        $this->router->syncStack($stack, $job);
        $this->events->publish('stack.deployed', ['stack' => $stack->getName(), 'commit' => substr($revision->getCommit(), 0, 12), 'outcome' => 'switched'], $this->ids($stack), 'stack.deployed:'.$revision->getId());

        return ['revision' => $revision->getNumber(), 'commit' => $revision->getCommit(), 'status' => 'succeeded', 'services' => count($reported)];
    }

    /** The job gave up: record why on the revision and on the stack (the operator sees the command to run, the missing variables, the failing service). */
    public function failed(Stack $stack, ?StackRevision $revision, Job $job): void
    {
        $error = ['code' => $job->getErrorCode() ?? 'internal.error', 'params' => $job->getErrorParams()];
        $images = isset($error['params']['images']) && is_string($error['params']['images']) && $error['params']['images'] !== '' ? array_map('trim', explode(', ', $error['params']['images'])) : [];
        $images === [] || $error['images'] = $images;
        $revision === null || ($revision->isFinished() ? $revision->annotate($error) : $revision->fail($error)); // a rolled back revision keeps its status, the reason is added
        $running = $stack->getCurrentRevisionId() !== null;
        $stack->setStatus($running ? 'online' : 'error');
        $stack->setDiagnosis($running ? null : $error);
        $this->em->flush();
        $this->events->publish('stack.deploy_failed', ['stack' => $stack->getName(), 'code' => $error['code']], $this->ids($stack), 'stack.deploy_failed:'.$job->getId());
    }

    /**
     * Start, stop or restart the stack, or one Compose service. A whole-stack restart carries the variables again (`env`, nested per service): this is how
     * changed variables reach the services, without a new build.
     *
     * @return array<string, mixed>
     */
    public function control(Stack $stack, string $action, ?string $composeService, Job $job): array
    {
        $stack->getCurrentRevisionId() !== null || throw new JobFailure('stack.not_deployed');
        $op = 'workload.'.$action;
        $args = $composeService === null ? [] : ['composeService' => $composeService];
        if ($action === 'restart' && $composeService === null) {
            $services = array_keys($stack->getConfig()['services'] ?? []);
            $revision = $this->em->find(StackRevision::class, (string) $stack->getCurrentRevisionId());
            $missing = $this->missing($stack, $revision, $services);
            $missing === [] || throw new JobFailure('stack.variables_missing', ['variables' => implode(', ', $missing), 'count' => count($missing)]);
            $args['env'] = $this->env($this->variables->forDeploy($stack, $services));
        }
        try {
            $this->cells->call($stack->getEnvironment(), $op, ['service' => $stack->getWorkload()] + $args, $job->step($op.($composeService ?? '')));
        } catch (NexusdException $e) {
            throw StackErrors::handles($e) ? StackErrors::failure($e, $stack) : $e;
        }
        if ($composeService === null) {
            $stack->setStatus($action === 'stop' ? 'stopped' : 'online');
            $action === 'restart' && $stack->setEnvDirty(false);
            $this->em->flush();
        }

        return ['action' => $action, 'service' => $composeService];
    }

    /**
     * Removes the stack: routes off, instances and network away (the volumes stay unless `$purgeData`, ADR-0030 section 7), deploy key gone, records gone.
     * The domains stay, without a route.
     *
     * @return array<string, mixed>
     */
    public function delete(Stack $stack, bool $purgeData, Job $job): array
    {
        $stack->setStatus('deleting');
        $this->em->flush();
        foreach ($this->em->getRepository(Domain::class)->findBy(['stackId' => $stack->getId()]) as $domain) {
            $domain->routeToStack(null);
            $this->router->sync($domain, $job);
        }
        $this->cells->idempotent($stack->getEnvironment(), 'workload.delete', ['service' => $stack->getWorkload(), 'purgeData' => $purgeData], $job->step('workload.delete'));
        try {
            $this->cells->client($stack->getEnvironment())->call('stack.key.delete', ['stackId' => $stack->stackId()], $job->step('stack.key.delete'));
        } catch (NexusdException $e) {
            in_array($e->httpStatus, [404, 409], true) || throw $e; // no key (any more) is as good as a deleted one
        }
        $this->audit->record($job->getActor(), 'stack.deleted', $stack->getName(), ['stackId' => $stack->getId(), 'purgeData' => $purgeData]);
        $this->em->createQuery('DELETE '.StackVariable::class.' v WHERE v.stack = :s')->setParameter('s', $stack)->execute();
        $this->em->createQuery('DELETE '.StackRevision::class.' r WHERE r.stack = :s')->setParameter('s', $stack)->execute();
        $this->em->remove($stack);
        $this->em->flush();

        return ['purgeData' => $purgeData];
    }

    /** Routes the domains of the stack again (the routed service or port changed). */
    public function route(Stack $stack, Job $job): array
    {
        $this->router->syncStack($stack, $job);

        return ['domains' => $this->em->getRepository(Domain::class)->count(['stackId' => $stack->getId()])];
    }

    /**
     * What `workload.deploy` takes (contracts/nexusd-ops.md, "workload.deploy mit Stack"): the commit as `source.ref`, the decisions per service,
     * the variables nested per service. Everything not set stays `null`.
     *
     * @param array<string, array<string, string>> $env
     *
     * @return array<string, mixed>
     */
    public function payload(Stack $stack, StackRevision $revision, array $env): array
    {
        $config = $revision->getConfig();
        $route = $config['route'] ?? null;
        $services = [];
        foreach ($config['services'] ?? [] as $name => $s) {
            $services[$name] = ['limits' => ['cpu' => (int) $s['cpu'], 'memoryMB' => (int) $s['memoryMB'], 'diskGB' => (int) ($s['diskGB'] ?? 5)]]
                + (is_array($route) && ($route['service'] ?? null) === $name ? ['routePort' => (int) $route['port']] : []);
        }
        $volumes = [];
        foreach ($config['volumes'] ?? [] as $name => $v) {
            $volumes[$name] = ['sizeGB' => (int) $v['sizeGB']];
        }

        return [
            'label' => substr((string) preg_replace('/[^A-Za-z0-9 ._-]/', '', $stack->getName()), 0, 64), 'kind' => 'app', 'runtime' => 'compose',
            'source' => ['git' => $stack->getRepo(), 'ref' => $revision->getCommit()], 'image' => null, 'catalog' => null, 'port' => null,
            'env' => $this->env($env), 'healthCheck' => null, 'exclusiveVolume' => false, 'policyExceptions' => [],
            'stack' => [
                'id' => $stack->stackId(), 'ref' => (string) ($config['refName'] ?? $stack->getRef()), 'commit' => $revision->getCommit(), 'composeSha256' => $revision->getComposeSha256(),
                'services' => (object) $services, 'volumes' => (object) $volumes, 'egress' => array_values($config['egress'] ?? []), 'buildHosts' => array_values($config['buildHosts'] ?? []),
            ],
        ];
    }

    /** `service.NAME` missing for a revision: what the Compose file needs (stored with the revision) that the store does not hold. @return list<string> */
    private function missing(Stack $stack, ?StackRevision $revision, array $services): array
    {
        $required = $revision?->getConfig()['required'] ?? array_map(static fn (array $r): string => $r['service'].'.'.$r['name'], StackModel::required($stack->getInspected()['compose'] ?? null));
        $have = [];
        foreach ($this->variables->list($stack) as $v) {
            $have[$v['service'].'.'.$v['name']] = true;
        }

        return array_values(array_filter($required, static fn (string $k): bool => !isset($have[$k])));
    }

    /** @param array<string, array<string, string>> $env */
    private function env(array $env): \stdClass
    {
        return (object) array_map(static fn (array $vars): \stdClass => (object) $vars, $env);
    }

    /** One call per attempt: while a build runs on at nexusd (`backend.error`, `reason: build_running`) ask again after a pause. @return array<string, mixed> */
    private function deployCall(Stack $stack, array $payload, Job $job): array
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->cells->call($stack->getEnvironment(), 'workload.deploy', ['service' => $stack->getWorkload()] + $payload, $job->step('workload.deploy:'.$attempt));
            } catch (NexusdException $e) {
                if (!StackErrors::isBuildRunning($e)) {
                    throw $e;
                }
                if ($attempt >= self::BUILD_ATTEMPTS) {
                    throw new JobFailure('stack.build_still_running', ['attempts' => $attempt]);
                }
                $this->wait(self::BACKOFF[min($attempt - 1, count(self::BACKOFF) - 1)]);
            }
        }
    }

    private function wait(int $seconds): void
    {
        self::$sleeper === null ? sleep($seconds) : (self::$sleeper)($seconds);
    }

    /** The errors the operator must know about at once: the server does not approve the stack, or GitHub's host key does not match. */
    private function refused(Stack $stack, NexusdException $e): void
    {
        $ids = $this->ids($stack);
        if (in_array($e->errorCode, ['stack.not_approved', 'stack.ref_not_allowed'], true)) {
            $this->events->publish('stack.approval_missing', ['stack' => $stack->getName(), 'reason' => (string) ($e->params['reason'] ?? $e->errorCode)], $ids, 'stack.approval_missing:'.$stack->getId().':'.gmdate('YmdH'));
        } elseif ($e->errorCode === 'stack.host_key_mismatch') {
            $this->events->publish('stack.host_key_mismatch', ['stack' => $stack->getName()], $ids, 'stack.host_key_mismatch:'.$stack->getId().':'.gmdate('YmdH'));
        }
    }

    private function nextNumber(Stack $stack): int
    {
        return (($this->revisions($stack)[0] ?? null)?->getNumber() ?? 0) + 1;
    }

    private function addRevision(Stack $stack, StackRevision $revision): StackRevision
    {
        $this->em->persist($revision);
        $this->em->flush();

        return $revision;
    }

    /** @return array<string, string> */
    private function ids(Stack $stack): array
    {
        return ['customerId' => $stack->customerId(), 'subscriptionId' => (string) $stack->subscriptionId(), 'projectId' => $stack->projectId(), 'environmentId' => $stack->getEnvironment()->getId(), 'stackId' => $stack->getId()];
    }
}
