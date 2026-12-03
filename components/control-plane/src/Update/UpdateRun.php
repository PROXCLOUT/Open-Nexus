<?php

declare(strict_types=1);

namespace App\Update;

use App\Entity\Event;
use App\Entity\Job;
use App\Event\Events;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Node\Nodes;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The outcome of a platform update that outlives the job (installer mode, contracts/update-feed.md "Ablauf"): the installer restarts
 * nexusd and the panel itself, so no process can wait for it. The job only starts the run and records it here (setting `update.run`);
 * `finalize()` (tick, status endpoint) reads `host.info` and publishes `update.applied` or `update.failed` exactly once.
 */
final readonly class UpdateRun
{
    /** Same limit as nexusd's detached run */
    public const DEADLINE = 'PT30M';

    public function __construct(
        private Settings $settings,
        private NexusdClients $clients,
        private Nodes $nodes,
        private Events $events,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{state: string, version: string, jobId: string, previous: ?string, startedAt: string, finishedAt?: string, code?: string}|null the latest run: running, succeeded or failed */
    public function current(): ?array
    {
        return $this->settings->getJson('update.run');
    }

    public function begin(Job $job, string $version, ?string $previous): void
    {
        $this->settings->setJson('update.run', [
            'state' => 'running', 'version' => $version, 'jobId' => $job->getId(), 'previous' => $previous,
            'startedAt' => $this->now()->format('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /** Reads the host once; unreachable (restart) is not an outcome. @return string none, running, succeeded, failed */
    public function finalize(): string
    {
        $run = $this->current();
        if ($run === null || $run['state'] !== 'running') {
            return 'none';
        }

        try {
            $info = $this->clients->for($this->nodes->local())->call('host.info');
        } catch (NexusdException) {
            $info = null; // nexusd or panel restarts: wait for the next look
        }
        $update = $info['update'] ?? null;
        $mine = is_array($update) && ($update['version'] ?? null) === $run['version'];

        if ($mine && $update['state'] === 'failed') {
            return $this->fail($run, 'update.install_failed');
        }
        if ($info !== null && (($mine && $update['state'] === 'succeeded')
            || (version_compare((string) $info['version'], $run['version'], '>=') && !($mine && $update['state'] === 'running')))) {
            $this->succeed($run);

            return 'succeeded';
        }
        if ($this->now() > (new \DateTimeImmutable($run['startedAt']))->add(new \DateInterval(self::DEADLINE))) {
            return $this->fail($run, 'update.timeout');
        }

        return 'running';
    }

    /** The update is in place: forget the notice, resolve the open ones, report once (the dedupe key is the job). */
    public function applied(string $jobId, string $version, ?string $previous, bool $rebootRequired): void
    {
        $this->settings->setJson('update.available', null);
        foreach ($this->em->getRepository(Event::class)->findBy(['key' => ['update.available', 'update.security_available']]) as $pending) {
            if (version_compare((string) $pending->getParams()['version'], $version, '<=')) {
                $pending->resolve();
            }
        }
        $this->em->flush();
        $this->events->publish('update.applied', ['version' => $version, 'previous' => $previous, 'rebootRequired' => $rebootRequired], [], 'update.applied:'.$jobId);
    }

    public function failed(string $jobId, string $version, ?string $code): void
    {
        $this->events->publish('update.failed', ['version' => $version, 'code' => $code], [], 'update.failed:'.$jobId);
    }

    /** @param array<string, mixed> $run */
    private function succeed(array $run): void
    {
        $this->settings->setJson('update.run', ['state' => 'succeeded', 'finishedAt' => $this->now()->format('Y-m-d\TH:i:s\Z')] + $run);
        $this->applied($run['jobId'], $run['version'], $run['previous'], false);
        $this->reflect($run['jobId'], static fn (Job $job) => $job->setResult(['phase' => 'applied', 'version' => $run['version']]));
    }

    /** @param array<string, mixed> $run */
    private function fail(array $run, string $code): string
    {
        $this->settings->setJson('update.run', ['state' => 'failed', 'code' => $code, 'finishedAt' => $this->now()->format('Y-m-d\TH:i:s\Z')] + $run);
        $this->failed($run['jobId'], $run['version'], $code);
        $this->reflect($run['jobId'], static fn (Job $job) => $job->fail($code, []));

        return 'failed';
    }

    /** The job ended when the run started; the real outcome is written back so the job log tells the truth. */
    private function reflect(string $jobId, callable $change): void
    {
        $job = $this->em->find(Job::class, $jobId);
        if ($job !== null) {
            $change($job);
            $this->em->flush();
        }
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
