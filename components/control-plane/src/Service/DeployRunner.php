<?php

declare(strict_types=1);

namespace App\Service;

use App\Backup\BackupTaker;
use App\Catalog\Catalog;
use App\Domain\DomainRouter;
use App\Entity\Deployment;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

/** Runs deployments: backup first (rollback point incl. data), `workload.deploy`, then the routes. */
final readonly class DeployRunner
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private BackupTaker $backups,
        private EnvStore $env,
        private DomainRouter $router,
        private Events $events,
    ) {
    }

    /** Idempotent: a deployment that already succeeded is left alone. */
    public function deploy(Deployment $deployment, Job $job): void
    {
        $service = $deployment->getService();
        $subscription = $service->getSubscription();
        if ($deployment->getStatus() === 'succeeded') {
            return;
        }
        $this->assertRunnable($service);

        $deployment->start($job->getId());
        $service->setStatus('deploying');
        $this->em->flush();

        $deployment->attachBackup($this->backups->take($subscription, 'pre-deploy: '.$service->getName(), 'pre-deploy', $job, 'backup'));
        $result = $this->cells->call($subscription, 'workload.deploy', $this->payload($service, $deployment->getRef()), $job->step('workload.deploy'));

        $deployment->finish('succeeded', $result['revision'] ?? null);
        $service->setStatus('online');
        $service->setCurrentDeploymentId($deployment->getId());
        $this->em->flush();
        $this->router->syncService($service, $job);
        $this->events->publish('service.deployed', ['service' => $service->getName(), 'subscription' => $subscription->getName(), 'revision' => $deployment->getRevision()], $this->ids($service), 'service.deployed:'.$deployment->getId());
    }

    /** The deployment failed for good: mark it, set the service to `error`, tell the developers. */
    public function fail(Deployment $deployment, ?string $code): void
    {
        $service = $deployment->getService();
        $deployment->finish('failed');
        $service->setStatus('error');
        $this->em->flush();
        $this->events->publish('service.deploy_failed', ['service' => $service->getName(), 'subscription' => $service->getSubscription()->getName(), 'code' => $code ?? 'internal.error'], $this->ids($service), 'service.deploy_failed:'.$deployment->getId());
    }

    /** Applies changed environment (nexusd only receives it with `workload.deploy`): same code again, no new deployment record. */
    public function redeployInPlace(Service $service, Job $job): void
    {
        $this->assertRunnable($service);
        $current = $service->getCurrentDeploymentId() === null ? null : $this->em->find(Deployment::class, $service->getCurrentDeploymentId());
        $result = $this->cells->call($service->getSubscription(), 'workload.deploy', $this->payload($service, $current?->getRef()), $job->step('redeploy:'.$service->getId()));
        $service->setStatus('online');
        $service->setEnvDirty(false);
        $current?->finish('succeeded', $result['revision'] ?? null);
        $this->em->flush();
    }

    /** What `workload.deploy` receives (contracts/nexusd-ops.md): unused fields are null. @return array<string, mixed> */
    public function payload(Service $service, ?string $ref): array
    {
        $spec = $service->getSpec();
        $payload = ['service' => $service->getName(), 'kind' => $service->getKind(), 'runtime' => null, 'source' => null, 'image' => null, 'catalog' => null, 'port' => null];
        $git = static fn (array $s): array => ['git' => $s['url'], 'ref' => $ref ?? $s['branch']];

        $payload = match ($service->getKind()) {
            'website' => [
                'runtime' => $spec['runtime'],
                'source' => $spec['source'] === null ? null : $git($spec['source']),
            ] + $payload,
            'app' => ($spec['source']['type'] === 'git'
                ? ['runtime' => $spec['build'], 'source' => $git($spec['source'])]
                : ['runtime' => 'image', 'image' => ['name' => $spec['source']['image'], 'tag' => $spec['source']['tag']]]) + ['port' => $spec['port']] + $payload,
            default => [
                'runtime' => 'compose',
                'catalog' => ['id' => $spec['catalogId'], 'inputs' => (object) ($spec['inputs'] + $this->secretInputs($service))],
                'port' => $spec['port'],
            ] + $payload,
        };

        return $payload + ['env' => (object) $this->env->forDeploy($service)];
    }

    /** @return array<string, string> catalog inputs of type secret, taken from the managed environment */
    private function secretInputs(Service $service): array
    {
        $env = $this->env->plain($service);
        $inputs = [];
        foreach (Catalog::find($service->getSpec()['catalogId'])['inputs'] as $field) {
            if ($field['type'] === 'secret' && isset($env[EnvStore::catalogKey($field['key'])])) {
                $inputs[$field['key']] = $env[EnvStore::catalogKey($field['key'])];
            }
        }

        return $inputs;
    }

    private function assertRunnable(Service $service): void
    {
        $subscription = $service->getSubscription();
        $subscription->getStatus() === 'provisioning' && throw JobFailure::notReady();
        $subscription->isActive() || throw new JobFailure('subscription.not_ready');
    }

    /** @return array<string, string> */
    public function ids(Service $service): array
    {
        return ['customerId' => $service->customerId(), 'subscriptionId' => $service->getSubscription()->getId(), 'serviceId' => $service->getId()];
    }
}
