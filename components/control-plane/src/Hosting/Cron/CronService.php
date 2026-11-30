<?php

declare(strict_types=1);

namespace App\Hosting\Cron;

use App\Api\ProblemException;
use App\Entity\CronJob;
use App\Entity\CronRun;
use App\Entity\Environment;
use App\Entity\Service;
use App\Event\Events;
use App\Hosting\HostingErrors;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Cron jobs of an environment: the crontab of the cell (`cron.set`), runs (`cron.run`) and the scheduled starts. */
final class CronService
{
    public const KEEP_RUNS = 50;

    public function __construct(private readonly EntityManagerInterface $em, private readonly Cells $cells, private readonly Events $events)
    {
    }

    /** Writes the complete crontab of the environment's cell from the stored jobs. */
    public function sync(Environment $environment): void
    {
        $jobs = [];
        foreach ($this->em->getRepository(CronJob::class)->findBy(['environment' => $environment], ['createdAt' => 'ASC']) as $job) {
            $service = $job->getServiceId() === null ? null : $this->em->find(Service::class, $job->getServiceId());
            $jobs[] = [
                'id' => $job->getId(), 'schedule' => $job->getSchedule(), 'timezone' => $job->getTimezone(), 'command' => $job->getCommand(),
                'service' => $service?->getWorkload(), 'enabled' => $job->isEnabled(), 'timeoutSeconds' => $job->getTimeoutSeconds(),
            ];
        }
        HostingErrors::guard(fn () => $this->cells->call($environment, 'cron.set', ['jobs' => $jobs]));
    }

    /** Runs the job now and keeps the result. @throws ProblemException 409 environment.not_ready */
    public function run(CronJob $job, string $trigger): CronRun
    {
        $environment = $job->getEnvironment();
        $environment->isActive() || throw ProblemException::conflict('environment.not_ready');
        $result = HostingErrors::guard(fn () => $this->cells->call($environment, 'cron.run', ['jobId' => $job->getId()]));
        $started = new \DateTimeImmutable((string) ($result['startedAt'] ?? 'now'));
        $run = new CronRun($job, $trigger, $started, (int) ($result['durationMs'] ?? 0), (int) ($result['exitCode'] ?? 0), mb_substr((string) ($result['output'] ?? ''), -8192));
        $job->recordRun($started, $run->getExitCode());
        $this->em->persist($run);
        $this->em->flush();
        $this->prune($job);
        if ($run->getExitCode() !== 0 && $job->notifiesOnFailure()) {
            $this->events->publish('cron.job_failed', ['job' => $job->getName(), 'environment' => $environment->getName(), 'exitCode' => $run->getExitCode()], [
                'customerId' => $environment->customerId(), 'subscriptionId' => (string) $environment->subscriptionId(), 'projectId' => $environment->projectId(), 'environmentId' => $environment->getId(),
            ], 'cron.job_failed:'.$run->getId());
        }

        return $run;
    }

    /**
     * Starts the jobs that are due in the minute of `$now` (once per minute and job). Environments whose node cannot run cron
     * (backend without `cron.run`) are skipped silently.
     *
     * @return int number of runs
     */
    public function tick(\DateTimeImmutable $now): int
    {
        $minute = $now->setTimezone(new \DateTimeZone('UTC'))->format('YmdHi');
        $runs = 0;
        foreach ($this->em->getRepository(CronJob::class)->findBy(['enabled' => true]) as $job) {
            // a job whose environment was purged (SQLite keeps no cascade) must not stop the whole tick (found on the real
            // host: "Entity Environment … was not found" every minute); it is removed
            try {
                $environment = $job->getEnvironment();
                $environment->isActive();
            } catch (\Doctrine\ORM\EntityNotFoundException) {
                $this->em->getConnection()->executeStatement('DELETE FROM cron_runs WHERE job_id = ?', [$job->getId()]);
                $this->em->getConnection()->executeStatement('DELETE FROM cron_jobs WHERE id = ?', [$job->getId()]);
                $this->em->detach($job);
                continue;
            }
            if ($job->getLastTick() === $minute || !$environment->isActive() || !$environment->getSubscription()->isActive()) {
                continue;
            }
            try {
                $local = $now->setTimezone(new \DateTimeZone($job->getTimezone()));
                if (!CronSchedule::parse($job->getSchedule())->matches($local)) {
                    continue;
                }
            } catch (ProblemException|\Exception) {
                continue;
            }
            $job->markTick($minute);
            $this->em->flush();
            try {
                $this->run($job, 'schedule');
                ++$runs;
            } catch (NexusdException|ProblemException) {
                // the backend cannot run it now; the next matching minute tries again
            }
        }

        return $runs;
    }

    private function prune(CronJob $job): void
    {
        $old = $this->em->createQueryBuilder()->select('r')->from(CronRun::class, 'r')->where('r.job = :j')->setParameter('j', $job)
            ->orderBy('r.startedAt', 'DESC')->setFirstResult(self::KEEP_RUNS)->setMaxResults(500)->getQuery()->getResult();
        foreach ($old as $run) {
            $this->em->remove($run);
        }
        $old === [] || $this->em->flush();
    }
}
