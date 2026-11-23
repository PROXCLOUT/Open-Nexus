<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\Job;
use App\Entity\Subscription;
use App\Event\Events;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Takes a snapshot of a subscription's cell and records it as a Backup (also used before deployments, restores and moves). */
final readonly class BackupTaker
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Events $events)
    {
    }

    /** New backup row plus snapshot. @param string $step name of the nexusd step inside the job (request id) */
    public function take(Subscription $subscription, string $label, string $kind, Job $job, string $step): Backup
    {
        $backup = new Backup($subscription, mb_substr($label, 0, 80), $kind);
        $this->em->persist($backup);
        $this->em->flush();

        return $this->run($backup, $job, $step);
    }

    /** Runs the snapshot for an existing `creating` backup; idempotent for a backup that is already ready. */
    public function run(Backup $backup, Job $job, string $step): Backup
    {
        if ($backup->isReady()) {
            return $backup;
        }
        $subscription = $backup->getSubscription();
        try {
            $snapshot = $this->cells->call($subscription, 'snapshot.create', ['label' => $backup->getLabel()], $job->step($step));
        } catch (\Throwable $e) {
            if (!$e instanceof NexusdException || !$e->isRetryable() || $job->getAttempts() >= Job::MAX_ATTEMPTS) {
                $backup->markFailed();
                $this->em->flush();
                $this->events->publish(
                    'backup.failed',
                    ['subscription' => $subscription->getName(), 'label' => $backup->getLabel(), 'code' => $e instanceof NexusdException ? $e->errorCode : 'internal.error'],
                    ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId(), 'backupId' => $backup->getId()],
                    'backup.failed:'.$backup->getId(),
                );
            }

            throw $e;
        }
        $backup->markReady((string) $snapshot['id'], $snapshot['sizeBytes'] ?? null);
        $this->em->flush();

        return $backup;
    }
}
