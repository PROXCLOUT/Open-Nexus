<?php

declare(strict_types=1);

namespace App\Hosting\Package;

use App\Entity\Job;
use App\Entity\ProjectPackage;
use App\Event\Events;
use App\Hosting\HostingDiagnosis;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class PackageJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Events $events)
    {
    }

    public static function types(): array
    {
        return ['package.install', 'package.update', 'package.remove'];
    }

    public function run(Job $job): ?array
    {
        $package = $this->em->find(ProjectPackage::class, $job->getPayload()['packageId']);
        if ($package === null) {
            if ($job->getType() === 'package.remove') {
                return null;
            }
            throw new JobFailure('package.not_found');
        }
        $package->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();
        match ($job->getType()) {
            'package.install' => $this->install($package, $job, $package->allowsScripts()),
            'package.update' => $this->update($package, $job),
            default => $this->remove($package, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        $package = $this->em->find(ProjectPackage::class, $job->getPayload()['packageId'] ?? '');
        if ($package === null) {
            return;
        }
        $code = (string) ($job->getErrorCode() ?? 'internal.error');
        if ($job->getType() === 'package.install') {
            $package->setStatus('failed');
            $package->setDiagnosis(HostingDiagnosis::of($code, [], ['projectId' => $package->projectId()]));
            $this->events->publish('package.install_failed', ['name' => $package->getName(), 'service' => $package->getService()->getName(), 'code' => $code], ['customerId' => $package->customerId(), 'subscriptionId' => (string) $package->subscriptionId(), 'projectId' => $package->projectId(), 'environmentId' => $package->getEnvironment()->getId()], 'package.install_failed:'.$job->getId());
        } else {
            $package->setStatus($package->getStatus() === 'removing' ? 'disabled' : $package->getStatus());
        }
        $this->em->flush();
    }

    private function install(ProjectPackage $package, Job $job, bool $allowScripts): void
    {
        $package->setStatus('installing');
        $this->em->flush();
        $args = ['source' => $package->getSource(), 'name' => $package->getName(), 'version' => $package->getVersion(), 'integrity' => (string) ($package->getIntegrity() ?? $package->getSha256()), 'allowScripts' => $allowScripts, 'dev' => $package->isDev()]
            + ($package->getSnapshot() === null ? [] : ['snapshot' => $package->getSnapshot()]);
        $result = $this->cells->call($package->getService(), 'package.install', $args, $job->step('install'));
        $first = $result['resolved'][0] ?? [];
        $package->installed($package->getVersion(), $package->getSource() === 'npm' ? ($first['integrity'] ?? null) : null);
        $this->em->flush();
    }

    private function update(ProjectPackage $package, Job $job): void
    {
        $p = $job->getPayload();
        if ($p['allowScripts'] !== null) {
            $package->changeScripts((bool) $p['allowScripts'], $p['reason']);
            $this->install($package, $job, (bool) $p['allowScripts']);
        }
        if ($p['enabled'] !== null) {
            // nexusd has no operation to take a package out of the runtime path: the state is kept here, the package must still be present
            $listed = $this->cells->call($package->getService(), 'package.list', ['source' => $package->getSource()], $job->step('list'))['packages'] ?? [];
            array_filter($listed, static fn (array $l) => $l['name'] === $package->getName()) !== [] || throw new JobFailure('package.not_found');
            $package->setStatus($p['enabled'] ? 'active' : 'disabled');
        }
        $this->em->flush();
    }

    private function remove(ProjectPackage $package, Job $job): void
    {
        $package->setStatus('removing');
        $this->em->flush();
        try {
            $this->cells->call($package->getService(), 'package.remove', ['source' => $package->getSource(), 'name' => $package->getName()], $job->step('remove'));
        } catch (NexusdException $e) {
            if ($e->errorCode !== 'package.not_found') {
                throw $e;
            }
        }
        $this->em->remove($package);
        $this->em->flush();
    }
}
