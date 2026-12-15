<?php

declare(strict_types=1);

namespace App\Store;

use App\Audit\Audit;
use App\Backup\BackupTaker;
use App\Entity\Backup;
use App\Entity\Job;
use App\Entity\Service;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Service\DeployRunner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `service.store_update` (ADR-0018, addendum "Updates"): updates an installed store template to a newer published version, in place.
 *
 *  1. a snapshot of the environment first (`pre-deploy`, kept like every deployment snapshot),
 *  2. the `update` script of the NEW version in the cell of the service, with the inputs of the install (hidden ones from the defaults of the new
 *     version) and the secrets typed for this run (never stored: they travel encrypted in the job payload, which is cleaned when the job ends),
 *  3. the `healthcheck` of the new version.
 *
 * Only after all of that does the service record the new version. A failing script leaves the old version recorded, the job carries the log and
 * the snapshot (`result.backupId`), and the service remembers the failure (`storeUpdate.lastFailure`) so that the restore can be offered.
 */
final readonly class StoreUpdateJobs implements JobAction
{
    /** @var list<string> payload keys that hold what a person typed for this run */
    private const PRIVATE = ['inputs'];

    public function __construct(
        private EntityManagerInterface $em,
        private LocalStore $local,
        private StoreScripts $scripts,
        private TemplateRuns $runs,
        private StoreUpdates $updates,
        private BackupTaker $backups,
        private JobLog $log,
        private Audit $audit,
        private DeployRunner $runner,
    ) {
    }

    public static function types(): array
    {
        return ['service.store_update'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        $service = $this->em->find(Service::class, $payload['serviceId']) ?? throw new JobFailure('service.not_found');
        $to = (string) $payload['toVersion'];
        $from = (string) $payload['fromVersion'];
        if (($service->getSpec()['version'] ?? null) === $to) {
            return $job->getResult(); // a retry after the version was recorded
        }
        $environment = $service->getEnvironment();
        $environment->isActive() || throw JobFailure::notReady();
        $itemId = (string) $service->getSpec()['catalogId'];
        $item = $this->local->find($itemId);
        $new = $this->local->version($item, $to)->getContent();
        // the plan already refused this; a version published in between could still change the picture
        if (($reason = $this->updates->blocked($item, $from, $to)) !== null) {
            throw new JobFailure('store.update_requires_reinstall', ['reason' => $reason]);
        }

        $given = $this->scripts->unpack((string) $payload['inputs']);
        $resolved = $this->runs->resolve($service, $new['inputs'], array_map(static fn (array $i) => $i['v'], $given));
        $values = $this->runs->environment($service, $new, $resolved);
        $secrets = $values['secretValues'];

        $result = $job->getResult() ?? [];
        $backup = isset($result['backupId']) ? $this->em->find(Backup::class, $result['backupId']) : null;
        if ($backup === null) {
            $backup = $this->log->step($job, 'backup', null, 'snapshot of the environment before the update', fn () => $this->backups->take($environment, mb_substr('pre-update: '.$service->getName().' '.$from.' → '.$to, 0, 80), 'pre-deploy', $job, 'backup', $service), $secrets);
            $job->setResult(['backupId' => $backup->getId(), 'fromVersion' => $from, 'toVersion' => $to]);
            $this->em->flush();
        }

        $runs = [];
        foreach (['update', 'healthcheck'] as $phase) {
            $run = $this->scripts->runForService($service, $to, $phase, $new, $values['env'], $values['secretKeys'], $values['secretValues'], $job);
            if ($run === null) {
                continue;
            }
            $runs[] = $run;
            if ($run['exitCode'] === 0 && $phase === 'update') {
                $this->restartApp($service, $job); // the new code is in place: the app of the stack runs it before the health check looks
            }
            if ($run['exitCode'] !== 0) {
                $phase === 'update' && ($new['scripts']['healthcheck'] ?? null) !== null && $this->log->skip($job, 'script_healthcheck', 'update failed');
                $job->setResult(['backupId' => $backup->getId(), 'fromVersion' => $from, 'toVersion' => $to, 'scriptRuns' => $runs]);
                $this->em->flush();

                throw new JobFailure('store.update_failed', ['phase' => $phase, 'exitCode' => $run['exitCode'], 'backupId' => $backup->getId()]);
            }
        }

        // only now the service records the new version; plain values of inputs the new version adds stay with the service, secrets never
        $spec = $service->getSpec();
        $plain = $spec['inputs'] ?? [];
        foreach ($new['inputs'] as $field) {
            if ($field['type'] !== 'password' && isset($resolved[$field['key']])) {
                $plain[$field['key']] = $this->plainValue($field['type'], $resolved[$field['key']]['v']);
            }
        }
        unset($spec['updateFailure']);
        $service->setSpec(['version' => $to, 'inputs' => $plain, 'updatedAt' => gmdate('Y-m-d\TH:i:s\Z')] + $spec);
        $service->setStatus('online');
        $service->setDiagnosis(null);
        $this->em->flush();
        $this->audit->recordIds(
            $job->getActor(), 'store.service.updated', $service->getId(),
            ['item' => $itemId, 'name' => $service->getName(), 'from' => $from, 'to' => $to, 'backupId' => $backup->getId(), 'digest' => $this->local->version($item, $to)->getDigest()],
            $service->customerId(), $service->subscriptionId(), $service->projectId(),
        );
        $job->scrubPayload(self::PRIVATE);

        return ['serviceId' => $service->getId(), 'fromVersion' => $from, 'toVersion' => $to, 'backupId' => $backup->getId(), 'scriptRuns' => $runs];
    }

    /** The Node.js app of the stack (if any) restarts with its environment after the update script, before the health check. */
    private function restartApp(Service $carrier, Job $job): void
    {
        $appId = $carrier->getSpec()['stack']['appId'] ?? null;
        $app = is_string($appId) ? $this->em->find(Service::class, $appId) : null;
        if ($app === null) {
            return;
        }
        $this->log->step($job, 'app_restart', 'workload.restart', $app->getName(), fn () => $this->runner->restartWithEnv($app, $job));
    }

    public function failed(Job $job): void
    {
        $payload = $job->getPayload();
        $job->scrubPayload(self::PRIVATE);
        $service = $this->em->find(Service::class, $payload['serviceId'] ?? '');
        if ($service === null) {
            $this->em->flush();

            return;
        }
        $result = $job->getResult() ?? [];
        $spec = $service->getSpec();
        $service->setSpec(['updateFailure' => [
            'toVersion' => (string) ($payload['toVersion'] ?? ''), 'jobId' => $job->getId(), 'backupId' => $result['backupId'] ?? null, 'code' => $job->getErrorCode(),
            'phase' => $job->getErrorParams()['phase'] ?? null, 'at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]] + $spec);
        $service->getStatus() === 'deploying' && $service->setStatus('online'); // the old version stays recorded and keeps its place
        $this->audit->recordIds($job->getActor(), 'store.service.update_failed', $service->getId(), ['item' => (string) ($spec['catalogId'] ?? ''), 'name' => $service->getName(), 'from' => (string) ($payload['fromVersion'] ?? ''), 'to' => (string) ($payload['toVersion'] ?? ''), 'backupId' => $result['backupId'] ?? '', 'code' => (string) $job->getErrorCode()], $service->customerId(), $service->subscriptionId(), $service->projectId());
        $this->em->flush();
    }

    private function plainValue(string $type, string $value): string|int|bool
    {
        return match ($type) {
            'bool' => $value === 'true' || $value === '1',
            'number' => is_numeric($value) ? (int) $value : $value,
            default => $value,
        };
    }
}
