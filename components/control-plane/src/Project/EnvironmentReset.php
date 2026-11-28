<?php

declare(strict_types=1);

namespace App\Project;

use App\Backup\BackupTaker;
use App\Entity\Backup;
use App\Entity\CronJob;
use App\Entity\CronRun;
use App\Entity\Environment;
use App\Entity\EnvironmentVar;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\SshUser;
use App\Hosting\Cron\CronService;
use App\Hosting\Files\FileGateway;
use App\Hosting\Ssh\SshGateway;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\Cells;
use App\Service\ServiceJobs;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Umgebung zurücksetzen": everything that runs in the environment goes (services of every kind, cron jobs, SSH users, optionally the shared
 * variables and the files under the cell root), the environment itself, its cell, its temporary address, its domains (without a route) and its
 * backups stay. One snapshot of the whole cell is taken first (`snapshot.create`, label `reset: <name>`); on top of that nexusd takes its own
 * protected snapshot before every `workload.delete`, `database.delete` and `files.delete` (ADR-0017 Nr. 2). Every step lands in the job log.
 * Store charges of removed services are released by `ServiceJobs::remove` (the same logic as a single deletion).
 */
final readonly class EnvironmentReset
{
    /** One `files.list` page; the root listing is repeated until it is empty (at most `MAX_ROUNDS` times, so a cell that keeps writing cannot hold the job forever). */
    private const MAX_ROUNDS = 20;

    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private BackupTaker $backups,
        private ServiceJobs $services,
        private CronService $cron,
        private FileGateway $files,
        private JobLog $log,
    ) {
    }

    /** What goes: counts for the plan. @return array{services: int, databases: int, cron: int, sshUsers: int, variables: int} */
    public function counts(Environment $environment): array
    {
        $services = $this->em->getRepository(Service::class)->findBy(['environment' => $environment]);

        return [
            'services' => count($services),
            'databases' => count(array_filter($services, static fn (Service $s) => $s->isDatabase())),
            'cron' => $this->em->getRepository(CronJob::class)->count(['environment' => $environment]),
            'sshUsers' => $this->em->getRepository(SshUser::class)->count(['environment' => $environment]),
            'variables' => $this->em->getRepository(EnvironmentVar::class)->count(['environment' => $environment]),
        ];
    }

    /** @return array<string, mixed> the job result: what was removed (names and kinds, no values) */
    public function run(Environment $environment, bool $deleteVariables, bool $wipeFiles, Job $job): array
    {
        $environment->isActive() || throw JobFailure::notReady();
        $name = $environment->getName();

        $backup = $this->log->step($job, 'snapshot', 'snapshot.create', 'reset: '.$name, fn () => $this->snapshot($environment, $job));

        $jobs = $this->em->getRepository(CronJob::class)->findBy(['environment' => $environment]);
        $this->log->step($job, 'cron', 'cron.set', count($jobs).' cron job(s)', function () use ($environment, $jobs): void {
            if ($jobs === []) {
                return;
            }
            $this->em->createQuery('DELETE '.CronRun::class.' r WHERE r.job IN (SELECT j.id FROM '.CronJob::class.' j WHERE j.environment = :e)')->setParameter('e', $environment)->execute();
            $this->em->createQuery('DELETE '.CronJob::class.' j WHERE j.environment = :e')->setParameter('e', $environment)->execute();
            $this->cron->sync($environment);
        });

        foreach ($this->em->getRepository(SshUser::class)->findBy(['environment' => $environment]) as $sshUser) {
            $this->log->step($job, 'ssh_user:'.$sshUser->getUsername(), 'ssh.user.delete', $sshUser->getUsername(), function () use ($environment, $sshUser, $job): void {
                $this->cells->idempotent($environment, 'ssh.user.delete', ['login' => $sshUser->getUsername().'@'.SshGateway::slug($environment)], $job->step('ssh:'.$sshUser->getId()));
                $this->em->remove($sshUser);
                $this->em->flush();
            });
        }

        $removed = [];
        // databases last: websites and apps stop using them first
        $services = $this->em->getRepository(Service::class)->findBy(['environment' => $environment], ['name' => 'ASC']);
        usort($services, static fn (Service $a, Service $b) => [$a->isDatabase(), $a->getName()] <=> [$b->isDatabase(), $b->getName()]);
        foreach ($services as $service) {
            $removed[] = ['name' => $service->getName(), 'kind' => $service->getKind()];
            $label = $service->getKind().' '.$service->getName();
            $this->log->step($job, 'service:'.$service->getName(), $service->isDatabase() ? 'database.delete' : 'workload.delete', $label, fn () => $this->services->remove($service, $job, false, 'reset:'.$service->getId()));
        }

        if ($deleteVariables) {
            $count = $this->em->getRepository(EnvironmentVar::class)->count(['environment' => $environment]);
            $this->log->step($job, 'variables', null, $count.' variable(s)', function () use ($environment): void {
                $this->em->createQuery('DELETE '.EnvironmentVar::class.' v WHERE v.environment = :e')->setParameter('e', $environment)->execute();
            });
        } else {
            $this->log->skip($job, 'variables', 'kept');
        }

        if ($wipeFiles) {
            $this->log->step($job, 'files', 'files.delete', '/srv/project', fn () => $this->wipe($environment));
        } else {
            $this->log->skip($job, 'files', 'kept');
        }

        // the audit event `environment.reset` is written by the job runner (actor, environment, options); names and snapshot are in the job result and log
        $this->em->flush();

        return ['removed' => $removed, 'backupId' => $backup->getId(), 'wipeFiles' => $wipeFiles, 'deleteVariables' => $deleteVariables];
    }

    /** A retried job reuses the snapshot it took before (label and time), so a retry does not pile up snapshots. */
    private function snapshot(Environment $environment, Job $job): Backup
    {
        $label = 'reset: '.mb_substr($environment->getName(), 0, 60);
        $existing = $this->em->createQueryBuilder()->select('b')->from(Backup::class, 'b')
            ->where('b.environment = :e AND b.label = :l AND b.status = :s AND b.createdAt >= :since')
            ->setParameter('e', $environment)->setParameter('l', $label)->setParameter('s', 'ready')->setParameter('since', $job->getCreatedAt())
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $existing ?? $this->backups->take($environment, $label, 'manual', $job, 'reset-snapshot');
    }

    /** Deletes what is directly under the root of the cell (`files.list` + `files.delete`, recursive; the root itself nexusd never deletes). @return int entries deleted */
    private function wipe(Environment $environment): int
    {
        $total = 0;
        for ($round = 0; $round < self::MAX_ROUNDS; ++$round) {
            $listing = $this->files->call($environment, 'files.list', ['path' => '/', 'limit' => 1000]);
            $paths = array_values(array_map(static fn (array $e) => '/'.ltrim((string) $e['name'], '/'), $listing['entries'] ?? []));
            if ($paths === []) {
                return $total;
            }
            $this->files->call($environment, 'files.delete', ['paths' => $paths, 'recursive' => true]);
            $total += count($paths);
            if (!($listing['truncated'] ?? false)) {
                return $total;
            }
        }

        return $total;
    }
}
