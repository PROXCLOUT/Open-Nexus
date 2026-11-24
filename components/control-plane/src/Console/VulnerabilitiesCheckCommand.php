<?php

declare(strict_types=1);

namespace App\Console;

use App\Bulk\BulkOperations;
use App\Software\SoftwareMaintenance;
use App\Vulnerability\Digest;
use App\Vulnerability\FeedSync;
use App\Vulnerability\Matcher;
use App\Vulnerability\VulnerabilitySettings;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The regular vulnerability run (a timer calls it every few minutes): at the scheduled time load the signed feed, match the inventory on every run
 * (versions change by updates), send due digests, announce automatic software updates, and close bulk operations whose items have ended.
 */
#[AsCommand('nexus:vulnerabilities:check', 'Load the vulnerability feed on schedule, match the inventory, send digests, run policy-driven software updates')]
final readonly class VulnerabilitiesCheckCommand
{
    public function __construct(
        private FeedSync $feed,
        private Matcher $matcher,
        private Digest $digest,
        private VulnerabilitySettings $settings,
        private SoftwareMaintenance $software,
        private BulkOperations $bulk,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if ($this->syncDue($now)) {
            $r = $this->feed->sync();
            $io->writeln('feed='.($r['ok'] ? 'ok entries='.$r['entries'].' changed='.$r['changed'] : (string) $r['code']));
        }
        $m = $this->matcher->run();
        $io->writeln(sprintf('match findings=%d new=%d fixed=%d announced=%d', $m['findings'], $m['new'], $m['fixed'], $m['announced']));
        $io->writeln('digests='.$this->digest->run());
        $io->writeln('software auto announced='.$this->software->announce().' started='.$this->software->autoUpdate());
        $io->writeln('bulk closed='.$this->bulk->syncOpen());

        return 0;
    }

    /** First run, or the schedule time has passed since the last load (daily, weekly on Monday, hourly) */
    private function syncDue(\DateTimeImmutable $now): bool
    {
        $last = $this->settings->state()['lastSyncAt'] ?? null;
        if ($last === null) {
            return true;
        }
        $last = new \DateTimeImmutable($last);
        $frequency = (string) $this->settings->raw('schedule.frequency');
        if ($frequency === 'hourly') {
            return $now >= $last->modify('+1 hour');
        }
        $zone = new \DateTimeZone((string) ($this->settings->raw('schedule.timezone') ?: 'UTC'));
        $time = (string) $this->settings->raw('schedule.time');
        $local = $now->setTimezone($zone);
        $slot = $local->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));
        if ($frequency === 'weekly') {
            $slot = $slot->modify('monday this week')->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));
        }

        return $local >= $slot && $last < $slot;
    }
}
