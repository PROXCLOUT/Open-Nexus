<?php

declare(strict_types=1);

namespace App\Job;

use App\Audit\Audit;
use App\Bulk\BulkGuard;
use App\Entity\Job;
use App\Nexusd\Actor;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class RunJobHandler
{
    /** @var array<string, JobAction>|null job type => action */
    private ?array $byType = null;

    /** @param iterable<JobAction> $actions */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Audit $audit,
        private readonly LoggerInterface $logger,
        private readonly Actor $nexusdActor,
        private readonly BulkGuard $bulk,
        #[AutowireIterator('nexus.job_action')]
        private readonly iterable $actions,
    ) {
    }

    public function __invoke(RunJob $message): void
    {
        $job = $this->em->find(Job::class, $message->jobId);
        if ($job === null || $job->isFinished()) {
            return; // redelivery of a finished job
        }

        if ($this->bulk->mustSkip($job)) { // an item of a canceled or stopped bulk operation: it was never started, nothing is undone
            $job->fail('bulk.canceled', []);
            $this->em->flush();

            return;
        }
        $job->start();
        $this->em->flush();
        $action = $this->action($job->getType());

        try {
            $result = $this->nexusdActor->as($job->getActorUserId(), $job->getActor(), static fn () => $action->run($job), $job->getNexusdActor());
        } catch (\Throwable $e) {
            if (!$e instanceof NexusdException && !$e instanceof JobFailure) {
                $this->logger->error('Job {id} ({type}) crashed: {message}', ['id' => $job->getId(), 'type' => $job->getType(), 'message' => $e->getMessage(), 'exception' => $e]);
            }
            $this->handleFailure($job, $action, $e);

            return;
        }

        $job->succeed($result ?? []);
        $this->audit->recordIds($job->getActor(), $job->getType(), $job->getTarget(), $job->getPayload() + ($job->getParentJobId() === null ? [] : ['bulk_id' => $job->getParentJobId()]), $job->getCustomerId(), $job->getSubscriptionId(), $job->getProjectId());
        $this->em->flush();
    }

    private function action(string $type): JobAction
    {
        if ($this->byType === null) {
            // built completely before it is kept: if one action cannot be created, the next job tries again instead of
            // finding a half map ("No action for job type ..." for every type after the broken one, real VPS 2026-12-03)
            $byType = [];
            foreach ($this->actions as $action) {
                foreach ($action::types() as $t) {
                    $byType[$t] = $action;
                }
            }
            $this->byType = $byType;
        }

        return $this->byType[$type] ?? throw new \LogicException("No action for job type '{$type}'");
    }

    /** Unexpected errors are retried like transient ones; the final attempt fails the job and runs the action's failure hook. */
    private function handleFailure(Job $job, JobAction $action, \Throwable $e): void
    {
        [$retryable, $code, $params] = match (true) {
            $e instanceof NexusdException => [$e->isRetryable(), $e->httpStatus === 0 && $e->errorCode === 'nexusd.unavailable' ? 'node.offline' : $e->publicCode(), []],
            $e instanceof JobFailure => [$e->retryable, $e->errorCode, $e->params],
            default => [true, 'internal.error', []],
        };

        if ($retryable && $job->getAttempts() < Job::MAX_ATTEMPTS) {
            $job->retryLater($code, $params);
            $this->em->flush();

            throw $e; // Messenger schedules the retry
        }

        $job->fail($code, $params);
        $this->audit->recordIds($job->getActor(), $job->getType().'.failed', $job->getTarget(), ['error' => $code], $job->getCustomerId(), $job->getSubscriptionId(), $job->getProjectId());
        $this->em->flush();
        $action->failed($job);
    }
}
