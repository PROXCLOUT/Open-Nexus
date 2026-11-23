<?php

declare(strict_types=1);

namespace App\Update;

use App\Api\Plan;
use App\Audit\Audit;
use App\Entity\Job;
use App\Entity\Subscription;
use App\Event\Events;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Applies security releases automatically inside the maintenance window. See contracts/update-feed.md */
final readonly class MaintenanceRunner
{
    public const ACTOR = 'system';

    public function __construct(
        private UpdateChecker $updates,
        private MaintenanceSettings $settings,
        private JobQueue $jobs,
        private Events $events,
        private Audit $audit,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Run every few minutes. Announces a pending security update once, starts the update once the window is open.
     *
     * @return string none (nothing to do), disabled, postponed, scheduled (announced, window not open), started
     */
    public function run(): string
    {
        $config = $this->settings->get();
        $available = $this->updates->status()['available'] ?? null;
        if ($available === null || !$available['security']) {
            return 'none';
        }
        if (!$config['autoApplySecurity']) {
            return 'disabled';
        }

        $version = $available['version'];
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if ($this->updates->postponedUntil($now) !== null) {
            return 'postponed'; // no announcement, no start: the operator holds the update back
        }
        $slot = MaintenanceWindow::nextOrCurrent($config['window'], $now);
        $this->announce($version, $slot['start']);

        if (!$slot['inside'] || $this->alreadyScheduled($version)) {
            return 'scheduled';
        }

        $plan = Plan::systemUpdate($version);
        $this->audit->record(self::ACTOR, 'system.update.auto', 'host', ['version' => $version, 'plan' => $plan->toArray()]);
        $this->jobs->enqueue('system.update', self::ACTOR, 'host', ['version' => $version], null, ['type' => 'system', 'id' => 'host']);

        return 'started';
    }

    /** One operator notice, and one customer notice per subscription, each once per version (dedupe keys). */
    private function announce(string $version, \DateTimeImmutable $start): void
    {
        $at = $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $this->events->publish('update.auto_scheduled', ['version' => $version, 'start' => $at], [], 'update.auto_scheduled:'.$version);
        foreach ($this->em->getRepository(Subscription::class)->findAll() as $subscription) {
            $this->events->publish(
                'maintenance.scheduled',
                ['start' => $at],
                ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()],
                'maintenance.scheduled:'.$version.':'.$subscription->getId(),
            );
        }
    }

    /** A job for this version exists (also a failed one: the operator decides about a retry, we do not loop). */
    private function alreadyScheduled(string $version): bool
    {
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'system.update']) as $job) {
            if (($job->getPayload()['version'] ?? null) === $version) {
                return true;
            }
        }

        return false;
    }
}
