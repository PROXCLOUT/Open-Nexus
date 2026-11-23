<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\Backup;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Store\Store;
use Doctrine\ORM\EntityManagerInterface;

/** Takes a snapshot of an environment's cell and records it as a Backup (also used before deployments, restores and moves). */
final readonly class BackupTaker
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Events $events)
    {
    }

    /** New backup row plus snapshot. @param string $step name of the nexusd step inside the job (request id) */
    public function take(Environment $environment, string $label, string $kind, Job $job, string $step, ?Service $service = null): Backup
    {
        $backup = new Backup($environment, mb_substr($label, 0, 80), $kind, $service?->getId());
        $this->em->persist($backup);
        $this->em->flush();

        return $this->run($backup, $job, $step);
    }

    /**
     * Runs the snapshot for an existing `creating` backup; idempotent for a backup that is already ready. Databases are
     * quiesced for the duration of the snapshot (N6); without a hook the snapshot is only crash consistent.
     */
    public function run(Backup $backup, Job $job, string $step): Backup
    {
        if ($backup->isReady()) {
            return $backup;
        }
        $environment = $backup->getEnvironment();
        $quiesce = $this->hasDatabase($environment);
        try {
            $snapshot = $this->cells->call($environment, 'snapshot.create', ['label' => $backup->getLabel(), 'quiesce' => $quiesce], $job->step($step));
        } catch (\Throwable $e) {
            if (!$e instanceof NexusdException || !$e->isRetryable() || $job->getAttempts() >= Job::MAX_ATTEMPTS) {
                $backup->markFailed();
                $this->em->flush();
                $this->events->publish(
                    'backup.failed',
                    ['subscription' => $environment->getSubscription()->getName(), 'label' => $backup->getLabel(), 'code' => $e instanceof NexusdException ? $e->errorCode : 'internal.error'],
                    self::ids($backup),
                    'backup.failed:'.$backup->getId(),
                );
            }

            throw $e;
        }
        $consistency = ($snapshot['consistency'] ?? 'crash') === 'application' ? 'application' : 'crash';
        $backup->markReady((string) $snapshot['id'], $snapshot['sizeBytes'] ?? null, $consistency);
        $this->em->flush();
        if ($quiesce && $consistency === 'crash') {
            $this->events->publish('backup.crash_consistent', ['subscription' => $environment->getSubscription()->getName(), 'label' => $backup->getLabel()], self::ids($backup), 'backup.crash_consistent:'.$backup->getId());
        }

        return $backup;
    }

    /** Records a snapshot nexusd made on its own (the one before a restore) as a ready backup. Idempotent: a retried job finds the row. */
    public function adopt(Environment $environment, string $label, string $kind, string $snapshotId): Backup
    {
        $existing = $this->em->getRepository(Backup::class)->findOneBy(['nexusdId' => $snapshotId]);
        if ($existing !== null) {
            return $existing;
        }
        $backup = new Backup($environment, mb_substr($label, 0, 80), $kind);
        $backup->markReady($snapshotId, null);
        $this->em->persist($backup);
        $this->em->flush();

        return $backup;
    }

    /** Databases (own services or those of catalog services) that need quiescing */
    private function hasDatabase(Environment $environment): bool
    {
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment]) as $service) {
            if ($service->isDatabase() || $service->getKind() === 'catalog' && (Store::template($service->getSpec()['catalogId'])['databases'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    public static function ids(Backup $backup): array
    {
        return ['customerId' => $backup->customerId(), 'subscriptionId' => (string) $backup->subscriptionId(), 'projectId' => $backup->projectId(), 'environmentId' => $backup->getEnvironment()->getId(), 'backupId' => $backup->getId()];
    }
}
