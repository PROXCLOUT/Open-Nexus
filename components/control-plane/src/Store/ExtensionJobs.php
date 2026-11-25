<?php

declare(strict_types=1);

namespace App\Store;

use App\Billing\StoreBilling;
use App\Entity\ExtensionInstallation;
use App\Entity\Job;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Job types of extensions. Stufe 4 defines only the form: installing pins the release and activates it, nothing runs on a node yet,
 * so there is no nexusd call; the jobs keep state and events in order.
 */
final readonly class ExtensionJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Events $events, private StoreScripts $scripts, private StoreCatalog $catalog, private StoreBilling $billing)
    {
    }

    public static function types(): array
    {
        return ['extension.install', 'extension.update', 'extension.remove', 'extension.purge'];
    }

    public function run(Job $job): ?array
    {
        $installation = $this->em->find(ExtensionInstallation::class, $job->getPayload()['installationId']) ?? throw new JobFailure('extension.not_found');
        $runs = match ($job->getType()) {
            'extension.install' => $this->install($installation, $job),
            'extension.update' => $this->update($installation, $job->getPayload()['toVersion'], $job),
            'extension.remove' => $this->remove($installation, $job),
            default => $this->purge($installation),
        };
        $this->em->flush();

        return $runs === [] ? null : ['scriptRuns' => $runs];
    }

    public function failed(Job $job): void
    {
        $installation = $this->em->find(ExtensionInstallation::class, $job->getPayload()['installationId'] ?? '');
        if ($installation !== null && $installation->getStatus() === 'installing') {
            $installation->setStatus('failed');
            $this->em->flush();
            $this->billing->releaseFor('extension', $installation->getId(), $job->getActor());
        }
    }

    /**
     * Local entries (ADR-0018) run `install` and `healthcheck` in the cell of the installation's environment. A failing script fails
     * the job and the installation (`failed`); the output stays on the job.
     *
     * @return list<array<string, mixed>>
     */
    private function install(ExtensionInstallation $installation, Job $job): array
    {
        if ($installation->getStatus() !== 'installing') {
            return [];
        }
        $runs = $this->phases($installation, ['install', 'healthcheck'], $installation->getVersion(), $job);
        $installation->setStatus('active');

        return $runs;
    }

    /** @return list<array<string, mixed>> */
    private function update(ExtensionInstallation $installation, string $version, Job $job): array
    {
        $release = Store::release($this->catalog->find($installation->getStoreItemId()) ?? [], $version) ?? throw new JobFailure('extension.not_found');
        $runs = $this->phases($installation, ['update', 'healthcheck'], $release['version'], $job); // only afterwards is the new version pinned
        $installation->update($release['version'], $release['digest'], $release['permissions'], $release['egress']);

        return $runs;
    }

    /**
     * @param list<string> $phases
     *
     * @return list<array<string, mixed>>
     */
    private function phases(ExtensionInstallation $installation, array $phases, string $version, Job $job): array
    {
        if (!str_starts_with($installation->getStoreItemId(), 'local.')) {
            return [];
        }
        $runs = [];
        foreach ($phases as $phase) {
            $run = $this->scripts->run($installation, $phase, $version, $job);
            if ($run === null) {
                continue;
            }
            $runs[] = $run;
            if ($run['exitCode'] !== 0) {
                $job->setResult(['scriptRuns' => $runs]);
                $this->em->flush();

                throw new JobFailure('store.script_failed', ['phase' => $phase, 'exitCode' => $run['exitCode']]);
            }
        }

        return $runs;
    }

    /**
     * `uninstall` runs first; a failing uninstall script never blocks the removal (the extension is only deactivated, its data stays,
     * N1): the job still succeeds and carries the run, and the failure is announced.
     *
     * @return list<array<string, mixed>>
     */
    private function remove(ExtensionInstallation $installation, Job $job): array
    {
        $runs = [];
        if ($installation->getStatus() !== 'removed' && str_starts_with($installation->getStoreItemId(), 'local.')) {
            $run = $this->scripts->run($installation, 'uninstall', $installation->getVersion(), $job);
            $run === null || $runs[] = $run;
        }
        $installation->remove();
        $this->billing->releaseFor('extension', $installation->getId(), $job->getActor());
        $this->events->publish(
            'extension.removed',
            ['extension' => $installation->getName(), 'dataRetainedUntil' => $installation->getDataRetainedUntil()?->format('Y-m-d\TH:i:s\Z')],
            ['customerId' => $installation->customerId(), 'subscriptionId' => (string) $installation->subscriptionId(), 'projectId' => $installation->projectId(), 'extensionId' => $installation->getId()],
            'extension.removed:'.$installation->getId().':'.$installation->getDataRetainedUntil()?->getTimestamp(),
        );

        return $runs;
    }

    /** @return list<array<string, mixed>> */
    private function purge(ExtensionInstallation $installation): array
    {
        $installation->getStatus() === 'removed' || throw new JobFailure('extension.not_removed');
        $this->em->remove($installation);

        return [];
    }
}
