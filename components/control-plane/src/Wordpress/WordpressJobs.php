<?php

declare(strict_types=1);

namespace App\Wordpress;

use App\Backup\BackupTaker;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\WordpressInstall;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Project\CellLifecycle;
use App\Project\EnvironmentJobs;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The jobs of the WordPress toolkit. Everything that changes a site takes a snapshot first (`plan.backup_before`); an update that leaves the
 * site unreadable is rolled back from that snapshot (N10). WP-CLI runs in nexusd, inside the cell, with fixed argument vectors.
 */
final readonly class WordpressJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private WordpressInstalls $installs,
        private BackupTaker $backups,
        private Events $events,
        private Secrets $secrets,
        private ClockInterface $clock,
        private EnvironmentJobs $environments,
        private CellLifecycle $lifecycle,
    ) {
    }

    public static function types(): array
    {
        return ['wordpress.scan', 'wordpress.update', 'wordpress.maintenance', 'wordpress.hardening', 'wordpress.reset_password', 'wordpress.search_replace', 'wordpress.clone_staging'];
    }

    public function run(Job $job): ?array
    {
        if ($job->getType() === 'wordpress.scan') {
            $environment = $this->em->find(Environment::class, $job->getPayload()['environmentId'] ?? '') ?? throw new JobFailure('environment.not_found');
            $environment->getStatus() === 'provisioning' && throw JobFailure::notReady();

            return $this->installs->scan($environment);
        }
        $install = $this->em->find(WordpressInstall::class, $job->getPayload()['installId'] ?? '') ?? throw new JobFailure('wordpress.not_found');
        $service = $this->em->find(Service::class, $install->getServiceId()) ?? throw new JobFailure('service.not_found');
        $install->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        return match ($job->getType()) {
            'wordpress.update' => ($job->getPayload()['mode'] ?? '') === 'plugin_state' ? $this->pluginState($job, $install, $service) : $this->update($job, $install, $service),
            'wordpress.maintenance' => $this->maintenance($job, $install, $service),
            'wordpress.hardening' => $this->hardening($job, $install, $service),
            'wordpress.reset_password' => $this->resetPassword($job, $install, $service),
            'wordpress.clone_staging' => $this->cloneStaging($job, $install, $service),
            default => $this->searchReplace($job, $install, $service),
        };
    }

    public function failed(Job $job): void
    {
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function call(Service $service, WordpressInstall $install, string $op, array $args, Job $job, string $step): array
    {
        return $this->cells->call($service, $op, ['path' => $install->getPath()] + $args, $job->step($step));
    }

    /**
     * @param array<string, mixed>|null $payload the update to apply when it is not the payload of the job (trial run on the staging clone)
     *
     * @return array<string, mixed>
     */
    private function update(Job $job, WordpressInstall $install, Service $service, ?array $payload = null): array
    {
        $p = $payload ?? $job->getPayload();
        $environment = $install->getEnvironment();
        $site = WordpressInstalls::host($install->getSiteUrl());
        $backup = $this->backups->take($environment, 'WordPress '.$site, 'pre-deploy', $job, 'snapshot');
        $report = ['updated' => [], 'failed' => [], 'dbUpdated' => false, 'backupId' => $backup->getId()];
        $component = 'wordpress';
        try {
            $base = ['core' => null, 'plugins' => [], 'themes' => [], 'state' => null, 'dryRun' => false];
            if (($p['core'] ?? false) === true) {
                $component = 'core';
                $to = (string) ($p['versions']['core'] ?? $install->getUpdateVersion() ?? '');
                $r = $this->call($service, $install, 'wp.update', ['mode' => 'core', 'core' => $to === '' ? null : ['version' => $to]] + $base, $job, 'core');
                $this->merge($report, $r);
            }
            foreach (['plugins' => 'plugins', 'themes' => 'themes'] as $kind => $mode) {
                if (($p[$kind] ?? []) !== []) {
                    $component = $kind;
                    $r = $this->call($service, $install, 'wp.update', ['mode' => $mode, $kind => array_values($p[$kind])] + $base, $job, $kind);
                    $this->merge($report, $r);
                }
            }
            $component = 'health';
            $this->installs->refresh($install); // the health check: the site still answers and WP-CLI can read it
        } catch (NexusdException|JobFailure $e) {
            $this->rollBack($job, $install, $backup->getNexusdId(), $site, $component, $e->errorCode);
        }
        if ($report['updated'] === [] && $report['failed'] !== []) {
            $this->failedEvent($job, $install, $site, 'wordpress.update_failed', false);
            throw new JobFailure('wordpress.update_failed', ['component' => (string) $report['failed'][0]['slug'], 'code' => (string) $report['failed'][0]['code'], 'rolledBack' => 'no']);
        }
        $this->events->publish(
            'wordpress.updated',
            ['site' => $site, 'count' => count($report['updated']), 'failed' => count($report['failed'])],
            $this->ids($install), 'wordpress.updated:'.$job->getId(),
        );

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed> $r       `WpUpdateResult`
     */
    private function merge(array &$report, array $r): void
    {
        array_push($report['updated'], ...($r['updated'] ?? []));
        array_push($report['failed'], ...($r['failed'] ?? []));
        $report['dbUpdated'] = $report['dbUpdated'] || ($r['dbUpdated'] ?? false);
    }

    private function rollBack(Job $job, WordpressInstall $install, ?string $snapshotId, string $site, string $component, string $code): never
    {
        $restored = false;
        if ($snapshotId !== null) {
            try {
                $this->cells->call($install->getEnvironment(), 'snapshot.restore', ['id' => $snapshotId], $job->step('restore'));
                $restored = true;
                $this->installs->refresh($install);
            } catch (NexusdException) {
                // the restore itself failed: the operator sees the failed job and the event
            }
        }
        $this->failedEvent($job, $install, $site, $code, $restored);

        throw new JobFailure('wordpress.update_failed', ['component' => $component, 'code' => mb_substr($code, 0, 60), 'rolledBack' => $restored ? 'yes' : 'no']);
    }

    private function failedEvent(Job $job, WordpressInstall $install, string $site, string $code, bool $rolledBack): void
    {
        $this->events->publish(
            'wordpress.update_failed',
            ['site' => $site, 'code' => mb_substr($code, 0, 60), 'rolledBack' => $rolledBack ? 'yes' : 'no'],
            $this->ids($install), 'wordpress.update_failed:'.$job->getId(),
        );
    }

    /** @return array<string, string> */
    private function ids(WordpressInstall $install): array
    {
        return array_filter(['customerId' => $install->customerId(), 'subscriptionId' => $install->subscriptionId(), 'serviceId' => $install->getServiceId(), 'environmentId' => $install->getEnvironment()->getId()]);
    }

    /** @return array<string, mixed> */
    private function pluginState(Job $job, WordpressInstall $install, Service $service): array
    {
        $p = $job->getPayload();
        $this->call($service, $install, 'wp.update', ['mode' => 'plugin_state', 'core' => null, 'plugins' => [], 'themes' => [], 'state' => ['slug' => (string) $p['slug'], 'active' => (bool) $p['active']], 'dryRun' => false], $job, 'state');
        $this->installs->refresh($install);

        return ['slug' => (string) $p['slug'], 'active' => (bool) $p['active']];
    }

    /** @return array<string, mixed> */
    private function maintenance(Job $job, WordpressInstall $install, Service $service): array
    {
        $p = $job->getPayload();
        $enabled = (bool) $p['enabled'];
        $this->call($service, $install, 'wp.maintenance', ['enabled' => $enabled], $job, 'maintenance');
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $install->setMaintenance($enabled, $enabled ? $now->modify('+'.(int) ($p['maxMinutes'] ?? 120).' minutes') : null);
        $this->em->flush();

        return ['enabled' => $enabled];
    }

    /** @return array<string, mixed> */
    private function hardening(Job $job, WordpressInstall $install, Service $service): array
    {
        $checks = array_values((array) ($job->getPayload()['checks'] ?? []));
        $this->backups->take($install->getEnvironment(), 'WordPress '.WordpressInstalls::host($install->getSiteUrl()), 'pre-deploy', $job, 'snapshot');
        $r = $this->call($service, $install, 'wp.hardening', ['checks' => $checks, 'mode' => 'apply'], $job, 'hardening');
        $this->installs->refresh($install);

        return ['results' => $r['results'] ?? []];
    }

    /** The new password is in the result of nexusd and goes straight into the one-time secret of the job: never into the job result, an event or a log. */
    private function resetPassword(Job $job, WordpressInstall $install, Service $service): array
    {
        $login = $job->getPayload()['userLogin'] ?? null;
        $r = $this->call($service, $install, 'wp.admin.reset_password', is_string($login) && $login !== '' ? ['userLogin' => $login] : [], $job, 'password');
        $job->setSecrets($this->secrets->encrypt(json_encode(['userLogin' => $r['userLogin'], 'password' => $r['password']], JSON_THROW_ON_ERROR)));
        $this->em->flush();

        return ['userLogin' => (string) $r['userLogin']];
    }

    /** @return array<string, mixed> */
    private function searchReplace(Job $job, WordpressInstall $install, Service $service): array
    {
        $p = $job->getPayload();
        $this->backups->take($install->getEnvironment(), 'WordPress '.WordpressInstalls::host($install->getSiteUrl()), 'pre-deploy', $job, 'snapshot');
        $r = $this->call($service, $install, 'wp.search_replace', ['search' => $p['values']['search'], 'replace' => $p['values']['replace'], 'tables' => $p['tables'], 'dryRun' => false], $job, 'replace');
        $this->installs->refresh($install);

        return ['replacements' => (int) ($r['replacements'] ?? 0), 'tables' => count((array) ($r['perTable'] ?? []))];
    }

    /**
     * Clone to staging: replace the old staging environment (marked for deletion), clone the environment with data (backup of the source, then
     * `cell.clone`; secrets are not copied), find the site in the clone and replace its address by the staging address (`wp.search_replace`,
     * serialisation safe). With `thenUpdate` the update is then applied to the CLONE only (trial run); production is not touched.
     * `discourageIndexing` and `disableMail` need the nexusd op `wp.clone` (not implemented yet); they are reported as `pending`.
     *
     * @return array<string, mixed>
     */
    private function cloneStaging(Job $job, WordpressInstall $install, Service $service): array
    {
        $p = $job->getPayload();
        $staging = $this->em->find(Environment::class, (string) ($p['environmentId'] ?? '')) ?? throw new JobFailure('environment.not_found');
        $old = isset($p['replaceId']) ? $this->em->find(Environment::class, (string) $p['replaceId']) : null;
        if ($old !== null && !$old->isPendingDeletion() && $old->getStatus() !== 'deleting') {
            $this->lifecycle->markEnvironment($old, $job);
        }
        $this->environments->create($staging, true, $job);

        $this->installs->scan($staging);
        $copy = $this->em->getRepository(Service::class)->findOneBy(['environment' => $staging, 'name' => $service->getName()]) ?? throw new JobFailure('wordpress.not_found');
        $clone = $this->em->getRepository(WordpressInstall::class)->findOneBy(['serviceId' => $copy->getId(), 'path' => $install->getPath()]) ?? throw new JobFailure('wordpress.not_found');
        $domain = $this->em->getRepository(Domain::class)->findOneBy(['service' => $copy]) ?? throw new JobFailure('wordpress.staging_unavailable');

        $from = rtrim($install->getSiteUrl(), '/');
        $to = 'https://'.$domain->getHostname();
        $replaced = 0;
        if ($from !== '' && $from !== $to) {
            $r = $this->call($copy, $clone, 'wp.search_replace', ['search' => $from, 'replace' => $to, 'tables' => 'prefix', 'dryRun' => false], $job, 'staging-url');
            $replaced = (int) ($r['replacements'] ?? 0);
        }
        $this->installs->refresh($clone);
        $install->setStagingEnvironmentId($staging->getId());
        $this->em->flush();

        $result = ['stagingEnvironmentId' => $staging->getId(), 'stagingInstallId' => $clone->getId(), 'url' => $to, 'replacements' => $replaced, 'pending' => array_values(array_filter([
            ($p['discourageIndexing'] ?? true) ? 'discourageIndexing' : null, ($p['disableMail'] ?? true) ? 'disableMail' : null,
        ]))];
        if (is_array($p['thenUpdate'] ?? null)) {
            $result['trial'] = $this->update($job, $clone, $copy, $p['thenUpdate']);
        }

        return $result;
    }
}
