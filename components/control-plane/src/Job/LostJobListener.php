<?php

declare(strict_types=1);

namespace App\Job;

use App\Entity\Job;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * When Messenger gives up on a job message (no more retries), the job must not stay "running" for ever, and the failure hook of its action runs like after any other final failure. Real host 2026-12-03: a
 * worker that ran during a code update did not know `project.create`, dropped the message after three retries, and the project
 * hung in "wird eingerichtet" until the job was dispatched again by hand. Such a job now fails with `job.lost`.
 */
#[AsEventListener]
final readonly class LostJobListener
{
    public function __construct(private EntityManagerInterface $em, private LoggerInterface $logger, private JobActions $actions)
    {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$message instanceof RunJob) {
            return;
        }
        $job = $this->em->find(Job::class, $message->jobId);
        if ($job === null || $job->isFinished()) {
            return;
        }
        $job->fail('job.lost', ['reason' => mb_substr($event->getThrowable()->getMessage(), 0, 300)]);
        $this->em->flush();
        $this->logger->error('Job {id} ({type}) given up by the worker: {message}', ['id' => $job->getId(), 'type' => $job->getType(), 'message' => $event->getThrowable()->getMessage()]);
        try { // like a failure inside the job: the resource must not stay in its transitional state (subscription "provisioning" for ever)
            $this->actions->for($job->getType())->failed($job);
        } catch (\Throwable $e) {
            $this->logger->error('Failure hook of lost job {id} ({type}) failed: {message}', ['id' => $job->getId(), 'type' => $job->getType(), 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
