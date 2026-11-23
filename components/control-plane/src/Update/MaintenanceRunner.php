<?php

declare(strict_types=1);

namespace App\Update;

use App\Api\Plan;
use App\Audit\Audit;
use App\Entity\Job;
use App\Entity\Project;
use App\Job\JobQueue;
use App\Notification\Notifier;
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
        private Notifier $notifier,
        private Audit $audit,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Run every few minutes. Announces a pending security update once, starts the update once the window is open.
     *
     * @return string none (nothing to do), disabled, scheduled (announced, window not open), started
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
        $slot = MaintenanceWindow::nextOrCurrent($config['window'], $now);
        $this->announce($version, $slot['start']);

        if (!$slot['inside'] || $this->alreadyScheduled($version)) {
            return 'scheduled';
        }

        $plan = Plan::systemUpdate($version);
        $this->audit->record(self::ACTOR, 'system.update.auto', 'host', ['version' => $version, 'plan' => $plan->toArray()]);
        $this->jobs->enqueue('system.update', null, self::ACTOR, 'host', ['version' => $version]);

        return 'started';
    }

    /** One operator notice and one customer notice per project, each once per version (dedupe keys). */
    private function announce(string $version, \DateTimeImmutable $start): void
    {
        $at = $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $this->notifier->notify('update.auto_scheduled', ['version' => $version, 'start' => $at], 'info', 'operator', null, '/operator/updates', 'update.auto_scheduled:'.$version);
        foreach ($this->em->getRepository(Project::class)->findAll() as $project) {
            $this->notifier->notify('maintenance.scheduled', ['start' => $at], 'info', 'customer', $project->getId(), '/studio', 'maintenance.scheduled:'.$version.':'.$project->getId());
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
