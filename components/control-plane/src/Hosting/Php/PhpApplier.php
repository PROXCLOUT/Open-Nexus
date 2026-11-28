<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Audit\Audit;
use App\Backup\BackupTaker;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Puts new PHP settings or a new version live: snapshot (minor change), runtime from the node store, `php.config.set` (graceful reload),
 * health check. A check that fails puts the old state back (automatic rollback) and the job fails with `php.upgrade_health_failed`.
 */
final readonly class PhpApplier
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private BackupTaker $backups,
        private Events $events,
        private Audit $audit,
        private PhpPolicy $policy,
        private JobLog $log,
    ) {
    }

    /**
     * @param array<string, mixed> $new normalized `PhpSettings` to apply
     *
     * @return array{from: string, to: string, fromPatch: string, patch: string, backupId: string|null}
     *
     * @throws JobFailure|NexusdException
     */
    public function apply(Service $service, array $new, Job $job, string $reason): array
    {
        $spec = $service->getSpec();
        $old = RuntimeSpecs::phpFilled($spec['php'] ?? []);
        $oldPatch = $spec['phpState']['patch'] ?? PhpFeed::latest($old['version']);
        $backupId = null;
        if ($old['version'] !== $new['version']) {
            $backupId = $this->backups->take($service->getEnvironment(), 'pre-php-upgrade: '.$service->getName(), 'pre-deploy', $job, 'php-backup', $service)->getId();
        }

        try {
            $patch = $this->push($service, $new, $job, 'apply');
            $this->healthy($service, $job, 'health') || throw new JobFailure('php.upgrade_health_failed', ['version' => $new['version']]);
        } catch (NexusdException $e) {
            if ($e->isRetryable() && $job->getAttempts() < Job::MAX_ATTEMPTS) {
                throw $e; // the retry applies again (every step is idempotent)
            }
            $this->rollBack($service, $old, $oldPatch, $new, $job, $e->errorCode);

            throw $e;
        } catch (JobFailure $e) {
            $this->rollBack($service, $old, $oldPatch, $new, $job, $e->errorCode);

            throw $e;
        }

        $spec['php'] = $new;
        $spec['phpState'] = $this->state($patch, $new);
        $service->setSpec($spec);
        $service->setDiagnosis(null);
        $this->em->flush();

        $ids = ['customerId' => $service->customerId(), 'subscriptionId' => (string) $service->subscriptionId(), 'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(), 'serviceId' => $service->getId()];
        $this->audit->recordIds($job->getActor(), $oldPatch === $patch && $old['version'] === $new['version'] ? 'php.config.updated' : 'php.upgraded', $service->getId(), ['from' => $oldPatch, 'to' => $patch, 'reason' => $reason, 'directives' => implode(',', PhpDirectives::changed($old, $new))], $service->customerId(), $service->subscriptionId(), $service->projectId());
        if ($oldPatch !== $patch) {
            $this->events->publish('php.upgraded', ['service' => $service->getName(), 'from' => $oldPatch, 'to' => $patch, 'subscription' => $service->getSubscription()->getName()], $ids, 'php.upgraded:'.$job->getId().':'.$service->getId());
        }

        return ['from' => $old['version'], 'to' => $new['version'], 'fromPatch' => $oldPatch, 'patch' => $patch, 'backupId' => $backupId];
    }

    /**
     * After a deployment: the new workload gets the ini and pool files of the service's settings (a service with plain defaults needs none).
     * Records the patch level the node reports.
     */
    public function configure(Service $service, Job $job): void
    {
        $spec = $service->getSpec();
        if (!PhpInventory::isPhp($service) || !isset($spec['php']) || RuntimeSpecs::isDefaultPhp($this->policy->resolve($spec['php']), $spec['runtime'])) {
            return;
        }
        $php = RuntimeSpecs::phpFilled($spec['php']);
        $patch = $this->push($service, $php, $job, 'deploy', false);
        $spec['phpState'] = $this->state($patch, $php);
        $service->setSpec($spec);
        $this->em->flush();
    }

    /**
     * What is live now: the patch level and what was sent (the resolved ini and extensions), so a later change of the system defaults can tell
     * which services still run the old values.
     *
     * @param array<string, mixed> $php normalized settings as stored (with `inherit`)
     *
     * @return array<string, mixed>
     */
    private function state(string $patch, array $php): array
    {
        $resolved = $this->policy->resolve($php);

        return ['patch' => $patch, 'appliedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'ini' => PhpDirectives::ini($resolved), 'extensions' => $resolved['extensions']];
    }

    /** @return string the exact patch version that is active now */
    private function push(Service $service, array $php, Job $job, string $step, bool $install = true): string
    {
        $php = $this->policy->resolve($php);
        $install && $this->log->step($job, 'php_'.$step.'_install', 'runtime.install', 'php '.$php['version'], fn () => $this->cells->call($service, 'runtime.install', [
            'kind' => 'php', 'version' => $php['version'],
            'settings' => ['engine' => $php['engine'], 'workerMode' => $php['workerMode'], 'extensions' => $php['extensions']] + RuntimeSpecs::phpPayload($php)['settings'],
        ], $job->step($step.':install')));
        $result = $this->log->step($job, 'php_'.$step.'_config', 'php.config.set', 'php '.$php['version'], fn () => $this->cells->call($service, 'php.config.set', [
            'version' => $php['version'], 'ini' => PhpDirectives::ini($php), 'fpm' => $php['fpm'], 'extensions' => $php['extensions'],
            'disableFunctions' => $this->policy->effectiveDisabledFunctions($php),
        ], $job->step($step.':config')));
        $patch = (string) ($result['version'] ?? '');

        return PhpFeed::isPatch($patch) ? $patch : PhpFeed::latest($php['version']);
    }

    private function healthy(Service $service, Job $job, string $step): bool
    {
        $status = $this->cells->call($service, 'workload.status', [], $job->step($step));

        return ($status['health'] ?? 'unknown') !== 'unhealthy' && ($status['state'] ?? '') !== 'failed';
    }

    /** @param array<string, mixed> $old @param array<string, mixed> $failed */
    private function rollBack(Service $service, array $old, string $oldPatch, array $failed, Job $job, string $code): void
    {
        $rolledBack = false;
        try {
            $this->push($service, $old, $job, 'rollback');
            $rolledBack = true;
        } catch (\Throwable) {
            // the original failure is what the job reports; the event says that the old state could not be restored
        }
        $ids = ['customerId' => $service->customerId(), 'subscriptionId' => (string) $service->subscriptionId(), 'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(), 'serviceId' => $service->getId()];
        $this->events->publish('php.upgrade_failed', ['service' => $service->getName(), 'version' => $failed['version'], 'code' => $code, 'rolledBack' => $rolledBack ? 'true' : 'false', 'subscription' => $service->getSubscription()->getName()], $ids, 'php.upgrade_failed:'.$job->getId().':'.$service->getId());
        $this->audit->recordIds($job->getActor(), 'php.upgrade.failed', $service->getId(), ['to' => $failed['version'], 'error' => $code, 'rolledBack' => $rolledBack], $service->customerId(), $service->subscriptionId(), $service->projectId());
    }
}
