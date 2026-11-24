<?php

declare(strict_types=1);

namespace App\Backup;

use App\Entity\BackupPolicy;
use App\Entity\BackupRun;
use App\Event\Events;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;

/** Starts the runs and restore tests that are due. Called every minute by `nexus:backup:run` (cron). The next dates move before the job is queued, so a slow run is never started twice. */
final readonly class BackupScheduler
{
    public function __construct(private EntityManagerInterface $em, private BackupPolicies $policies, private JobQueue $jobs, private Events $events)
    {
    }

    /** @return array{runs: int, restoreTests: int, overdue: int} */
    public function run(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $count = ['runs' => 0, 'restoreTests' => 0, 'overdue' => 0];
        foreach ($this->em->getRepository(BackupPolicy::class)->findBy(['enabled' => true]) as $policy) {
            if ($policy->getNextRunAt() !== null && $policy->getNextRunAt() <= $now) {
                $policy->scheduleNext($this->policies->nextRun($policy->getSchedule(), $now), $policy->getNextRestoreTestAt());
                $this->em->flush();
                if ($this->em->getRepository(BackupRun::class)->count(['policy' => $policy, 'status' => 'running']) === 0) {
                    $this->jobs->enqueue('backup_policy.run', JobQueue::SYSTEM, $policy->getName(), ['policyId' => $policy->getId(), 'trigger' => 'schedule'], null, ['type' => 'backup_policy', 'id' => $policy->getId()]);
                    ++$count['runs'];
                }
            }
            $test = $policy->getRestoreTest();
            if (($test['enabled'] ?? false) && $policy->getNextRestoreTestAt() !== null && $policy->getNextRestoreTestAt() <= $now && $policy->getLastSuccessAt() !== null) {
                $policy->scheduleNext($policy->getNextRunAt(), $this->policies->nextRestoreTest($test, $now));
                $this->em->flush();
                $this->jobs->enqueue('backup_policy.restore_test', JobQueue::SYSTEM, $policy->getName(), ['policyId' => $policy->getId(), 'trigger' => 'schedule'], null, ['type' => 'backup_policy', 'id' => $policy->getId()]);
                ++$count['restoreTests'];
            }
            // no passed restore test within twice the frequency although backups exist: say so (once a day)
            if (($test['enabled'] ?? false) && $policy->getLastSuccessAt() !== null) {
                $days = ($test['frequency'] ?? 'monthly') === 'weekly' ? 14 : 62;
                $since = $policy->getLastRestoreTestAt() ?? $policy->getCreatedAt();
                if ($since < $now->modify("-{$days} days")) {
                    $this->events->publish('backup.restore_test_overdue', ['policy' => $policy->getName(), 'days' => $days], ['backupPolicyId' => $policy->getId()] + ($policy->subscriptionId() === null ? [] : ['subscriptionId' => $policy->subscriptionId(), 'customerId' => $policy->customerId()]), 'backup.restore_test_overdue:'.$policy->getId().':'.$now->format('Y-m-d'));
                    ++$count['overdue'];
                }
            }
        }

        return $count;
    }
}
