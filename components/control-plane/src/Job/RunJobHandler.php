<?php

declare(strict_types=1);

namespace App\Job;

use App\Audit\Audit;
use App\Entity\Job;
use App\Nexusd\NexusdException;
use Psr\Log\LoggerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceProviderInterface;

#[AsMessageHandler]
final readonly class RunJobHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private Audit $audit,
        private LoggerInterface $logger,
        /** @var ServiceProviderInterface<JobAction> */
        #[AutowireLocator('nexus.job_action')]
        private ServiceProviderInterface $actions,
    ) {
    }

    public function __invoke(RunJob $message): void
    {
        $job = $this->em->find(Job::class, $message->jobId);
        if ($job === null || $job->isFinished()) {
            return; // redelivery of a finished job
        }

        $job->start();
        $this->em->flush();
        $action = $this->actions->get($job->getType());

        try {
            $action->run($job);
        } catch (\Throwable $e) {
            if (!$e instanceof NexusdException && !$e instanceof JobFailure) {
                $this->logger->error('Job {id} ({type}) crashed: {message}', ['id' => $job->getId(), 'type' => $job->getType(), 'message' => $e->getMessage(), 'exception' => $e]);
            }
            $this->handleFailure($job, $action, $e);

            return;
        }

        $job->succeed();
        $this->audit->record($job->getActor(), $job->getType(), $job->getTarget(), $job->getPayload());
        $this->em->flush();
    }

    /** Unexpected errors are retried like transient ones; the final attempt fails the job and runs the action's failure hook. */
    private function handleFailure(Job $job, JobAction $action, \Throwable $e): void
    {
        [$retryable, $code, $params] = match (true) {
            $e instanceof NexusdException => [$e->isRetryable(), $e->errorCode, []],
            $e instanceof JobFailure => [$e->retryable, $e->errorCode, $e->params],
            default => [true, 'internal.error', []],
        };

        if ($retryable && $job->getAttempts() < Job::MAX_ATTEMPTS) {
            $job->retryLater($code, $params);
            $this->em->flush();

            throw $e; // Messenger schedules the retry
        }

        $job->fail($code, $params);
        $this->audit->record($job->getActor(), $job->getType().'.failed', $job->getTarget(), ['error' => $code]);
        $this->em->flush();
        $action->failed($job);
    }
}
