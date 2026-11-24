<?php

declare(strict_types=1);

namespace App\Automation;

use App\Entity\Approval;
use App\Entity\Automation;
use App\Entity\AutomationRun;
use App\Hosting\Cron\CronSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** The clock of the engine (`nexus:automations:tick`, every 30 s): scheduled triggers, runs that are due again, approvals that ran out. */
final readonly class Scheduler
{
    public function __construct(private EntityManagerInterface $em, private Engine $engine, private MessageBusInterface $bus, private ClockInterface $clock)
    {
    }

    /** @return array{started: int, resumed: int, expired: int} */
    public function tick(): array
    {
        $now = $this->clock->now();

        return ['started' => $this->schedules($now), 'resumed' => $this->resume($now), 'expired' => $this->expire($now)];
    }

    /** Once per matching minute and automation (the minute is the idempotency key) */
    private function schedules(\DateTimeImmutable $now): int
    {
        $minute = $now->setTimezone(new \DateTimeZone('UTC'))->format('YmdHi');
        $started = 0;
        foreach ($this->em->getRepository(Automation::class)->findBy(['triggerType' => 'schedule', 'enabled' => true]) as $automation) {
            if ($automation->getLastTick() === $minute) {
                continue;
            }
            $trigger = $automation->getTrigger();
            try {
                $local = $now->setTimezone(new \DateTimeZone((string) $trigger['timezone']));
                if (!CronSchedule::parse((string) $trigger['cron'])->matches($local)) {
                    continue;
                }
            } catch (\Exception) {
                continue;
            }
            $automation->markTick($minute);
            $this->em->flush();
            $this->engine->start($automation, 'schedule', null, ['scheduledAt' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')], 'schedule:'.$automation->getId().':'.$minute) !== null && ++$started;
        }

        return $started;
    }

    /** A delayed run whose message was lost (restart, queue wiped) is picked up here */
    private function resume(\DateTimeImmutable $now): int
    {
        $due = $this->em->createQuery('SELECT r FROM '.AutomationRun::class.' r WHERE r.status IN (:open) AND ((r.resumeAt IS NOT NULL AND r.resumeAt <= :now) OR (r.resumeAt IS NULL AND r.updatedAt < :stale)) AND (r.claimedAt IS NULL OR r.claimedAt < :stale)')
            ->setParameter('open', [AutomationRun::QUEUED, AutomationRun::RUNNING])->setParameter('now', $now)->setParameter('stale', $now->modify('-2 minutes'))->setMaxResults(100)->getResult();
        foreach ($due as $run) {
            $this->bus->dispatch(new AdvanceRun($run->getId()));
        }

        return count($due);
    }

    private function expire(\DateTimeImmutable $now): int
    {
        $open = $this->em->createQuery('SELECT a FROM '.Approval::class.' a WHERE a.status = :s AND a.expiresAt <= :now')->setParameter('s', Approval::PENDING)->setParameter('now', $now)->setMaxResults(100)->getResult();
        foreach ($open as $approval) {
            $this->engine->decide($approval, Approval::EXPIRED, null, null);
        }

        return count($open);
    }
}
