<?php

declare(strict_types=1);

namespace App\Automation;

use App\Audit\Audit;
use App\Automation\Action\AiAction;
use App\Automation\Action\ApiAction;
use App\Automation\Action\HttpAction;
use App\Automation\Action\NotifyAction;
use App\Integration\ActionRunner;
use App\Integration\ExternalRefs;
use App\Integration\Integrations;
use App\Integration\Net\OutboundFailure;
use App\Entity\Approval;
use App\Entity\Automation;
use App\Entity\AutomationRun;
use App\Entity\User;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Wire;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The automation engine (ADR-0008): starts runs, executes their steps one after the other and keeps the record per step.
 *
 * Safety rules, all enforced here or in the actions it calls:
 * - a run acts with the rights of the automation's owner at the time of each step (never more), through the real API;
 * - steps come from the fixed catalog, templates only look data up, conditions only compare data (no code runs anywhere);
 * - at most 30 steps (the definition limit) and only forward jumps, so a run always ends;
 * - one run per event and automation (idempotency key), a run caused by an automation's own event is cut after depth 3, and an automation that starts
 *   too often in an hour is stopped (`automation.loop_detected`);
 * - a step that fails for a transient reason is retried three times with back-off, then it fails; `onError: continue` goes on with the next step.
 * - output of http and ai steps is stored as data; later steps may read it as values, nothing in it is ever interpreted as a step or a call.
 */
final class Engine
{
    public const MAX_DEPTH = 3;
    public const RUNS_PER_HOUR = 30;
    public const RUNS_PER_HOUR_HARD = 60;
    public const STEP_ATTEMPTS = 3;
    private const CLAIM_SECONDS = 300;
    private const RETRY_SECONDS = [30, 120, 600];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly Events $events,
        private readonly Audit $audit,
        private readonly ApiAction $api,
        private readonly HttpAction $http,
        private readonly NotifyAction $notify,
        private readonly AiAction $ai,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly ActionRunner $integrationActions,
        private readonly Integrations $integrations,
        private readonly ExternalRefs $externalRefs,
    ) {
    }

    /**
     * Creates a run and hands it to the queue (`$dispatch` false: the caller starts it, e.g. through a job). Returns null when this trigger was already handled (same idempotency key) or the automation is flooding.
     *
     * @param array<string, mixed> $params trigger data (`trigger.params`)
     */
    public function start(Automation $automation, string $triggerType, ?string $eventKey, array $params, ?string $idempotencyKey = null, int $depth = 0, ?string $startedBy = null, ?AutomationRun $retryOf = null, bool $dispatch = true): ?AutomationRun
    {
        if ($idempotencyKey !== null && $this->em->getRepository(AutomationRun::class)->findOneBy(['idempotencyKey' => $idempotencyKey]) !== null) {
            return null;
        }
        $recent = $triggerType === 'manual' ? 0 : $this->runsSince($automation->getId(), $this->clock->now()->modify('-1 hour'));
        if ($recent >= self::RUNS_PER_HOUR_HARD) {
            return null;
        }
        $definition = $retryOf?->getDefinition() ?? ['name' => $automation->getName(), 'trigger' => $automation->getTrigger(), 'steps' => $automation->getSteps()];
        $run = new AutomationRun(
            $automation->getId(),
            $retryOf?->getAutomationVersion() ?? $automation->getVersion(),
            $automation->customerId() ?: null,
            $automation->subscriptionId(),
            $definition,
            $triggerType,
            $eventKey,
            $params,
            $depth,
            $retryOf?->getId(),
            $idempotencyKey,
            $startedBy,
        );
        $run->setSteps(array_map(static fn (array $s) => ['stepId' => $s['id'], 'type' => $s['type'], 'status' => 'pending'], $definition['steps']));
        $this->em->persist($run);
        $automation->markRun($run->getStartedAt());
        if ($depth > self::MAX_DEPTH || $recent >= self::RUNS_PER_HOUR) {
            $run->fail(['code' => 'automation.loop_detected', 'params' => ['reason' => $depth > self::MAX_DEPTH ? 'depth' : 'rate']]);
            $this->em->flush();

            return $run; // visible in the history, no notification: telling about it would feed the loop
        }
        $this->em->flush();
        $dispatch && $this->bus->dispatch(new AdvanceRun($run->getId()));

        return $run;
    }

    /** Executes the run from its next step until it ends or has to wait (approval, delay, retry back-off). Safe to call again: a finished or claimed run is left alone. */
    public function advance(string $runId): void
    {
        $run = $this->em->find(AutomationRun::class, $runId);
        $now = $this->clock->now();
        if ($run === null || $run->isFinished() || $run->getStatus() === AutomationRun::WAITING_APPROVAL || ($run->getResumeAt() !== null && $run->getResumeAt() > $now)) {
            return;
        }
        $claimed = $this->em->createQuery('UPDATE '.AutomationRun::class.' r SET r.claimedAt = :now WHERE r.id = :id AND (r.claimedAt IS NULL OR r.claimedAt < :stale)')
            ->setParameter('now', $now)->setParameter('id', $runId)->setParameter('stale', $now->modify('-'.self::CLAIM_SECONDS.' seconds'))->execute();
        if ($claimed === 0) {
            return;
        }
        $this->em->refresh($run);
        try {
            $this->loop($run);
        } catch (\Throwable $e) {
            $this->logger->error('Automation run {id} crashed: {message}', ['id' => $runId, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->em->isOpen() && $this->failRun($run, 'internal.error', []);
        } finally {
            if ($this->em->isOpen()) {
                $run->claim(null);
                $this->em->flush();
            }
        }
    }

    /** The decision of a person (or the expiry): the run continues, fails, or goes on after a step with `onError: continue`. */
    public function decide(Approval $approval, string $status, ?string $by, ?string $comment): void
    {
        $approval->decide($status, $by, $comment);
        $run = $this->em->find(AutomationRun::class, $approval->getRunId());
        if ($run === null || $run->isFinished()) {
            $this->em->flush();

            return;
        }
        $steps = $run->getDefinition()['steps'];
        $records = $run->getSteps();
        $index = array_search($approval->getStepId(), array_column($steps, 'id'), true);
        if (!is_int($index)) {
            $this->em->flush();

            return;
        }
        $now = Wire::iso($this->clock->now());
        if ($status === Approval::APPROVED) {
            $records[$index] = [...$records[$index], 'status' => 'succeeded', 'output' => Redact::data(['approvalId' => $approval->getId(), 'decidedBy' => $by, 'comment' => $comment]), 'finishedAt' => $now];
            $run->setSteps($records);
            $run->setCursor($index + 1);
            $run->setStatus(AutomationRun::RUNNING);
            $this->em->flush();
            $this->bus->dispatch(new AdvanceRun($run->getId()));

            return;
        }
        $code = $status === Approval::EXPIRED ? 'approval.expired' : 'approval.rejected';
        $records[$index] = [...$records[$index], 'status' => 'failed', 'error' => ['code' => $code, 'params' => []], 'finishedAt' => $now];
        $run->setSteps($records);
        if (($steps[$index]['onError'] ?? 'stop') === 'continue') {
            $run->setCursor($index + 1);
            $run->setStatus(AutomationRun::RUNNING);
            $this->em->flush();
            $this->bus->dispatch(new AdvanceRun($run->getId()));

            return;
        }
        $this->failRun($run, $code, [], $approval->getStepId());
    }

    public function cancel(AutomationRun $run, string $by): void
    {
        $run->setStatus(AutomationRun::CANCELLED);
        $run->resumeAt(null);
        foreach ($this->em->getRepository(Approval::class)->findBy(['runId' => $run->getId(), 'status' => Approval::PENDING]) as $approval) {
            $approval->decide(Approval::REJECTED, $by, null);
        }
        $this->em->flush();
    }

    private function loop(AutomationRun $run): void
    {
        $steps = $run->getDefinition()['steps'];
        $automation = $this->em->find(Automation::class, $run->getAutomationId());
        if ($automation === null) {
            $this->failRun($run, 'automation.not_found', []);

            return;
        }
        $owner = $this->em->find(User::class, $automation->getOwnerId());
        if ($owner === null) {
            $this->failRun($run, 'automation.owner_unavailable', []);

            return;
        }
        $run->resumeAt(null);
        $run->setStatus(AutomationRun::RUNNING);
        $this->em->flush();
        $executed = 0;

        while (($i = $run->getCursor()) < count($steps)) {
            $this->em->refresh($run); // a cancel from outside ends the run at the next step boundary
            if ($run->isFinished() || $run->getStatus() === AutomationRun::WAITING_APPROVAL) {
                return;
            }
            if (++$executed > Catalog::MAX_STEPS) {
                $this->failRun($run, 'automation.max_steps', []);

                return;
            }
            $step = $steps[$i];
            $records = $run->getSteps();
            $rec = $records[$i];
            $now = $this->clock->now();

            if ($step['type'] === 'wait' && $rec['status'] === 'running' && isset($rec['_until'])) { // the delay of this step is over, or still running
                $until = new \DateTimeImmutable($rec['_until']);
                if ($until > $now) {
                    $run->resumeAt($until);
                    $this->em->flush();

                    return;
                }
                $records[$i] = [...$rec, 'status' => 'succeeded', 'output' => ['waitedSeconds' => (int) $step['config']['seconds']], 'finishedAt' => Wire::iso($now), 'durationMs' => max(0, ($now->getTimestamp() - (new \DateTimeImmutable($rec['startedAt']))->getTimestamp()) * 1000)];
                $run->setSteps($records);
                $run->setCursor($i + 1);
                $this->em->flush();
                continue;
            }

            $started = microtime(true);
            $rec = ['stepId' => $step['id'], 'type' => $step['type'], 'status' => 'running', 'startedAt' => Wire::iso($now), '_attempts' => $rec['_attempts'] ?? 0, 'input' => null, 'output' => null, 'error' => null];
            $records[$i] = $rec;
            $run->setSteps($records);
            $this->em->flush();

            try {
                $result = $this->execute($run, $automation, $owner, $step, $i);
            } catch (StepFailure $f) {
                if ($f->retryable && ($rec['_attempts']) < self::STEP_ATTEMPTS - 1) { // transient: try this step again later
                    $delay = self::RETRY_SECONDS[$rec['_attempts']] ?? 600;
                    $records[$i] = [...$rec, 'status' => 'pending', '_attempts' => $rec['_attempts'] + 1, 'error' => ['code' => $f->errorCode, 'params' => $f->params]];
                    $run->setSteps($records);
                    $run->resumeAt($now->modify("+{$delay} seconds"));
                    $this->em->flush();
                    $this->bus->dispatch(new AdvanceRun($run->getId()), [new DelayStamp($delay * 1000)]);

                    return;
                }
                $records[$i] = [...$rec, 'status' => 'failed', 'error' => ['code' => $f->errorCode, 'params' => $f->params], 'durationMs' => (int) round((microtime(true) - $started) * 1000), 'finishedAt' => Wire::iso($this->clock->now())];
                $run->setSteps($records);
                if (($step['onError'] ?? 'stop') === 'continue') {
                    $run->setCursor($i + 1);
                    $this->em->flush();
                    continue;
                }
                $this->failRun($run, $f->errorCode, $f->params, $step['id']);

                return;
            }

            if ($result['waiting'] ?? false) { // approval: the run rests until somebody decides
                return;
            }
            if (isset($result['delay'])) {
                $until = $now->modify('+'.$result['delay'].' seconds');
                $records[$i] = [...$rec, 'status' => 'running', '_until' => Wire::iso($until), 'output' => ['resumeAt' => Wire::iso($until)]];
                $run->setSteps($records);
                $run->resumeAt($until);
                $this->em->flush();
                $this->bus->dispatch(new AdvanceRun($run->getId()), [new DelayStamp($result['delay'] * 1000)]);

                return;
            }
            $done = Wire::iso($this->clock->now());
            $records[$i] = [...$rec, 'status' => 'succeeded', 'input' => Redact::data($result['input']), 'output' => Redact::data($result['output']), 'durationMs' => (int) round((microtime(true) - $started) * 1000), 'finishedAt' => $done];
            $next = $result['next'] ?? $i + 1;
            for ($k = $i + 1; $k < $next && $k < count($records); ++$k) {
                $records[$k] = [...$records[$k], 'status' => 'skipped'];
            }
            $run->setSteps($records);
            $run->setCursor($next);
            $this->em->flush();
        }

        $run->setStatus(AutomationRun::SUCCEEDED);
        $this->audit->log('automation.run_finished', [
            'actor' => ['type' => 'automation', 'id' => $run->getAutomationId(), 'on_behalf_of' => $automation->getOwnerId()],
            'resource' => ['type' => 'automation', 'id' => $run->getAutomationId()],
            'metadata' => ['run_id' => $run->getId(), 'status' => 'succeeded', 'steps' => count($steps)],
            'customer_id' => $run->getCustomerId(), 'subscription_id' => $run->getSubscriptionId(),
        ]);
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed> input, output, next (index of the next step) | waiting | delay
     *
     * @throws StepFailure
     */
    private function execute(AutomationRun $run, Automation $automation, User $owner, array $step, int $index): array
    {
        $context = $this->context($run);
        $config = Template::resolve($step['config'], $context);

        switch ($step['type']) {
            case 'condition':
                try {
                    $result = Expression::evaluate((string) $step['config']['expression'], $context);
                } catch (\InvalidArgumentException) {
                    throw new StepFailure('automation.expression_invalid');
                }
                $steps = $run->getDefinition()['steps'];
                $ids = array_column($steps, 'id');
                $target = $step['config'][$result ? 'then' : 'else'] ?? null;
                $next = $target === null ? $index + 1 : ($target === 'end' ? count($steps) : (int) array_search($target, $ids, true));

                return ['input' => ['expression' => $step['config']['expression']], 'output' => ['result' => $result], 'next' => $next];
            case 'wait':
                return ['delay' => (int) $step['config']['seconds']];
            case 'approval':
                return $this->requestApproval($run, $automation, $owner, $step, $index, $config, $context);
            case 'api':
                return $this->api->run($owner, $run->getSubscriptionId(), $config, $this->approvedBefore($run, $index));
            case 'http':
                return $this->http->run($config);
            case 'notify':
                return $this->notify->run($run, $step['id'], $automation->getName(), $config);
            case 'ai':
                return $this->ai->run($owner, $run->getSubscriptionId(), $config);
            case 'integration_action':
                return $this->integrationAction($run, $owner, $step, $config, $index);
            case 'lookup_ref':
                $owner->grants()->has('integration.read') || throw new StepFailure('auth.forbidden');
                $integration = $this->integrations->byKey((string) $config['integrationKey']) ?? throw new StepFailure('integration.not_found');
                $type = isset($config['resourceType']) ? (string) $config['resourceType'] : null;

                return ['input' => ['integration' => $integration->key, 'externalId' => (string) $config['externalId']] + ($type === null ? [] : ['resourceType' => $type]), 'output' => $this->externalRefs->lookup($integration, (string) $config['externalId'], $type)];
            default:
                throw new StepFailure('automation.step_unsupported');
        }
    }

    /**
     * Step `integration_action`: an action of an integration, run as the platform (integrations are operator business, not a right of the owner).
     * An action that writes needs an approved `approval` step before it in this run, unless it is marked safe. The answer is data: only the mapped fields go on.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed> $config resolved config
     *
     * @return array<string, mixed>
     *
     * @throws StepFailure
     */
    private function integrationAction(AutomationRun $run, User $owner, array $step, array $config, int $index): array
    {
        $integration = $this->integrations->byKey((string) $config['integrationKey']) ?? throw new StepFailure('integration.not_found');
        $action = $this->em->getRepository(\App\Entity\IntegrationAction::class)->findOneBy(['integrationId' => $integration->id, 'key' => (string) $config['actionKey']]) ?? throw new StepFailure('integrationaction.not_found');
        // the owner must still hold the right to read (or, for a writing action, to manage) integrations: a demoted owner cannot keep using them
        $owner->grants()->has(($action->def['sideEffects'] ?? 'write') === 'write' ? 'integration.manage' : 'integration.read') || throw new StepFailure('auth.forbidden');
        if (($action->def['sideEffects'] ?? 'write') === 'write' && !($action->def['safeForAutomations'] ?? false) && !$this->approvedBefore($run, $index)) {
            throw new StepFailure('automation.approval_required');
        }
        $input = is_array($config['input'] ?? null) ? $config['input'] : [];
        try {
            $result = $this->integrationActions->run($integration, $action, $input, ['run' => $run->getId(), 'step' => $step['id']], true, 'automation:'.$run->getAutomationId());
        } catch (OutboundFailure $f) {
            throw new StepFailure($f->errorCode, $f->params, $f->retryable);
        }

        return ['input' => ['integration' => $integration->key, 'action' => $action->key, 'input' => $input], 'output' => $result['output']];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $config
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function requestApproval(AutomationRun $run, Automation $automation, User $owner, array $step, int $index, array $config, array $context): array
    {
        $message = mb_substr((string) $config['message'], 0, 1000);
        $plan = $this->planOfNextApiStep($run, $owner, $index, $context);
        $approval = new Approval(
            $run->getId(),
            $run->getAutomationId(),
            $automation->getName(),
            $run->getCustomerId(),
            $run->getSubscriptionId(),
            $step['id'],
            $message,
            $plan,
            $this->clock->now()->modify('+'.(int) $step['config']['timeoutMinutes'].' minutes'),
        );
        $this->em->persist($approval);
        $records = $run->getSteps();
        $records[$index] = [...$records[$index], 'status' => 'waiting_approval', 'input' => Redact::data(['message' => $message] + ($plan === null ? [] : ['plan' => $plan])), '_approvalId' => $approval->getId()];
        $run->setSteps($records);
        $run->setStatus(AutomationRun::WAITING_APPROVAL);
        $this->em->flush();
        $this->events->publish(
            'approval.requested',
            ['automation' => $automation->getName(), 'approval' => $approval->getId(), 'message' => $message, 'depth' => $run->getDepth() + 1],
            $this->ids($run) + ['approvalId' => $approval->getId()],
            'approval.requested:'.$approval->getId(),
            null,
            $run->getSubscriptionId() === null ? ['operator'] : ['customer', 'developer'],
        );

        return ['waiting' => true];
    }

    /**
     * What the next `api` step would do, shown to the approver. Only operations that answer with a plan are asked (the others would run when asked).
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|null
     */
    private function planOfNextApiStep(AutomationRun $run, User $owner, int $index, array $context): ?array
    {
        $steps = $run->getDefinition()['steps'];
        for ($k = $index + 1; $k < count($steps); ++$k) {
            if ($steps[$k]['type'] === 'approval') {
                return null;
            }
            if ($steps[$k]['type'] === 'api') {
                try {
                    return $this->api->preview($owner, $run->getSubscriptionId(), Template::resolve($steps[$k]['config'], $context), $steps[$k]['id']);
                } catch (StepFailure) {
                    return null;
                }
            }
        }

        return null;
    }

    /** The nearest `approval` step before this one was approved in this run (contracts/openapi.yaml, AutomationStep rule 1). */
    private function approvedBefore(AutomationRun $run, int $index): bool
    {
        $steps = $run->getDefinition()['steps'];
        for ($k = $index - 1; $k >= 0; --$k) {
            if ($steps[$k]['type'] === 'approval') {
                return ($run->getSteps()[$k]['status'] ?? '') === 'succeeded';
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function context(AutomationRun $run): array
    {
        $steps = [];
        foreach ($run->getSteps() as $rec) {
            $steps[$rec['stepId']] = ['status' => $rec['status'], 'output' => $rec['output'] ?? null];
        }

        return [
            'trigger' => ['type' => $run->getTriggerType(), 'eventKey' => $run->getEventKey(), 'params' => $run->getTriggerParams()],
            'steps' => $steps,
            'automation' => ['id' => $run->getAutomationId(), 'name' => $run->getDefinition()['name'] ?? ''],
            'run' => ['id' => $run->getId()],
        ];
    }

    /** @param array<string, mixed> $params */
    private function failRun(AutomationRun $run, string $code, array $params, ?string $stepId = null): void
    {
        $run->fail(['code' => $code, 'params' => $params] + ($stepId === null ? [] : ['stepId' => $stepId]));
        $run->resumeAt(null);
        $automation = $this->em->find(Automation::class, $run->getAutomationId());
        $this->audit->log('automation.run_finished', [
            'actor' => ['type' => 'automation', 'id' => $run->getAutomationId(), 'on_behalf_of' => $automation?->getOwnerId()],
            'resource' => ['type' => 'automation', 'id' => $run->getAutomationId()],
            'metadata' => ['run_id' => $run->getId(), 'status' => 'failed', 'error_code' => $code, 'step_id' => $stepId],
            'customer_id' => $run->getCustomerId(), 'subscription_id' => $run->getSubscriptionId(), 'result' => 'failure',
        ]);
        $this->em->flush();
        $this->events->publish(
            'automation.run_failed',
            ['automation' => (string) ($run->getDefinition()['name'] ?? ''), 'run' => $run->getId(), 'step' => $stepId ?? '', 'code' => $code, 'depth' => $run->getDepth() + 1],
            $this->ids($run),
            'automation.run_failed:'.$run->getId(),
            null,
            $run->getSubscriptionId() === null ? ['operator'] : ['customer', 'developer'],
        );
    }

    /** @return array<string, string> */
    private function ids(AutomationRun $run): array
    {
        return ['automationId' => $run->getAutomationId(), 'runId' => $run->getId()]
            + ($run->getCustomerId() === null ? [] : ['customerId' => $run->getCustomerId()])
            + ($run->getSubscriptionId() === null ? [] : ['subscriptionId' => $run->getSubscriptionId()]);
    }

    private function runsSince(string $automationId, \DateTimeImmutable $since): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(r.id) FROM '.AutomationRun::class.' r WHERE r.automationId = :a AND r.startedAt >= :since')
            ->setParameter('a', $automationId)->setParameter('since', $since)->getSingleScalarResult();
    }
}
