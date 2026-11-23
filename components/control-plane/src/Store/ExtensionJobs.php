<?php

declare(strict_types=1);

namespace App\Store;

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
    public function __construct(private EntityManagerInterface $em, private Events $events)
    {
    }

    public static function types(): array
    {
        return ['extension.install', 'extension.update', 'extension.remove', 'extension.purge'];
    }

    public function run(Job $job): ?array
    {
        $installation = $this->em->find(ExtensionInstallation::class, $job->getPayload()['installationId']) ?? throw new JobFailure('extension.not_found');
        match ($job->getType()) {
            'extension.install' => $installation->getStatus() === 'installing' && $installation->setStatus('active'),
            'extension.update' => $this->update($installation, $job->getPayload()['toVersion']),
            'extension.remove' => $this->remove($installation),
            default => $this->purge($installation),
        };
        $this->em->flush();

        return null;
    }

    public function failed(Job $job): void
    {
        $installation = $this->em->find(ExtensionInstallation::class, $job->getPayload()['installationId'] ?? '');
        if ($installation !== null && $installation->getStatus() === 'installing') {
            $installation->setStatus('failed');
            $this->em->flush();
        }
    }

    private function update(ExtensionInstallation $installation, string $version): void
    {
        $release = Store::release(Store::find($installation->getStoreItemId()) ?? [], $version) ?? throw new JobFailure('extension.not_found');
        $installation->update($release['version'], $release['digest'], $release['permissions'], $release['egress']);
    }

    private function remove(ExtensionInstallation $installation): void
    {
        $installation->remove();
        $this->events->publish(
            'extension.removed',
            ['extension' => $installation->getName(), 'dataRetainedUntil' => $installation->getDataRetainedUntil()?->format('Y-m-d\TH:i:s\Z')],
            ['customerId' => $installation->customerId(), 'subscriptionId' => (string) $installation->subscriptionId(), 'projectId' => $installation->projectId(), 'extensionId' => $installation->getId()],
            'extension.removed:'.$installation->getId().':'.$installation->getDataRetainedUntil()?->getTimestamp(),
        );
    }

    private function purge(ExtensionInstallation $installation): void
    {
        $installation->getStatus() === 'removed' || throw new JobFailure('extension.not_removed');
        $this->em->remove($installation);
    }
}
