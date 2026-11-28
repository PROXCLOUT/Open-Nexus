<?php

declare(strict_types=1);

namespace App\Project;

use App\Backup\BackupTaker;
use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\EnvVar;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Domain\TemporaryAddresses;
use App\Nexusd\Cells;
use App\Nexusd\Label;
use App\Audit\Audit;
use App\Job\JobLog;
use App\Security\PurgeNow;
use App\Security\Secrets;
use App\Service\DeployRunner;
use App\Service\EnvStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Job types of an environment: create (preview = empty cell, staging = clone of the source), delete (mark), purge, promote.
 * Cloning never copies secrets (N-matrix, `preview.no_prod_secrets`): secrets arrive as `missing`, database credentials are new.
 */
final readonly class EnvironmentJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private CellLifecycle $lifecycle,
        private BackupTaker $backups,
        private DeployRunner $runner,
        private EnvStore $env,
        private Secrets $secrets,
        private TemporaryAddresses $addresses,
        private Removal $removal,
        private Audit $audit,
        private Events $events,
        private EnvironmentReset $reset,
        private JobLog $log,
    ) {
    }

    public static function types(): array
    {
        return ['environment.create', 'environment.delete', 'environment.purge', 'environment.purge_now', 'environment.promote', 'environment.env_apply', 'environment.reset', 'environment.delete_production'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        $environment = $this->em->find(Environment::class, $payload['environmentId']) ?? throw new JobFailure('environment.not_found');
        $result = null;
        match ($job->getType()) {
            'environment.reset' => $result = $this->reset->run($environment, (bool) ($payload['deleteVariables'] ?? false), (bool) ($payload['wipeFiles'] ?? false), $job),
            'environment.delete_production' => $this->deleteProduction($environment, (string) ($payload['successorId'] ?? ''), $job),
            'environment.create' => $this->create($environment, (bool) ($payload['copyData'] ?? false), $job),
            'environment.delete' => $this->lifecycle->markEnvironment($environment, $job),
            'environment.purge' => $this->purge($environment, $payload['approval'] ?? null, $job),
            'environment.purge_now' => $this->purgeNow($environment, $payload['approval'] ?? null, (string) $payload['reason'], $job),
            'environment.env_apply' => $this->applyEnv($environment, $payload['serviceIds'] ?? [], $job),
            default => $this->promote($environment, $payload['serviceIds'] ?? [], $job),
        };

        return $result;
    }

    /**
     * Deleting the production environment: the chosen successor takes over the role (its own cell, data and services; a promotion in the
     * sense of "becomes production", not the copy of deployments of `environment.promote`), then the old production is marked for deletion
     * like any environment (retention period; operators with `system.purge` may purge it at once, it is a `staging` from now on).
     * Idempotent: a retry finds the roles swapped and only marks.
     */
    private function deleteProduction(Environment $old, string $successorId, Job $job): void
    {
        $successor = $this->em->find(Environment::class, $successorId) ?? throw new JobFailure('environment.not_found');
        $successor->getProject()->getId() === $old->getProject()->getId() || throw new JobFailure('environment.not_found');
        if ($old->isProduction()) {
            $successor->isActive() || throw JobFailure::notReady();
            $this->log->step($job, 'promote', null, $successor->getName().' -> production', function () use ($old, $successor): void {
                $old->giveUpProduction();
                $successor->becomeProduction();
                $this->em->flush();
            });
            $this->audit->recordIds($job->getActor(), 'environment.production_changed', $successor->cellId(), ['environmentId' => $successor->getId(), 'name' => $successor->getName(), 'previousProductionId' => $old->getId(), 'previousName' => $old->getName()], $successor->customerId(), (string) $successor->subscriptionId(), $successor->projectId());
            $this->em->flush();
        } else {
            $this->log->skip($job, 'promote', 'done');
        }
        $this->log->step($job, 'mark_deleted', 'cell.delete', $old->getName(), fn () => $this->lifecycle->markEnvironment($old, $job));
        // the new production gets the production limits (a staging cell has half of the project's); also on a retry
        $this->log->step($job, 'limits', 'cell.update_limits', $successor->getName(), fn () => $this->lifecycle->applyLimits($successor->getProject(), $job));
    }

    /**
     * Shared variables changed: the affected services restart with the new environment (`workload.restart` + `env`, no build). A service
     * that is not running picks the values up when it starts; one that fails to restart does not stop the others (the job fails at the end).
     *
     * @param list<string> $serviceIds
     */
    private function applyEnv(Environment $environment, array $serviceIds, Job $job): void
    {
        $failed = [];
        foreach ($serviceIds as $id) {
            $service = $this->em->find(Service::class, $id);
            if ($service === null || $service->getEnvironment()->getId() !== $environment->getId() || $service->getStatus() !== 'online') {
                continue;
            }
            try {
                $this->runner->restartWithEnv($service, $job);
            } catch (JobFailure $e) {
                $failed[] = $service->getName();
            }
        }
        $failed === [] || throw new JobFailure('environment.env_restart_failed', ['services' => implode(',', $failed)]);
    }

    public function failed(Job $job): void
    {
        $environment = $this->em->find(Environment::class, $job->getPayload()['environmentId'] ?? '');
        if ($environment !== null && $job->getType() === 'environment.create') {
            $environment->setStatus('error');
            $this->em->flush();
        }
    }

    /** Also used by the WordPress clone to staging (`wordpress.clone_staging`): idempotent, so a retry of that job does not clone twice. */
    public function create(Environment $environment, bool $copyData, Job $job): void
    {
        if ($environment->isActive()) {
            return;
        }
        $source = $environment->getClonedFromId() === null ? null : $this->em->find(Environment::class, $environment->getClonedFromId());
        $label = Label::of($environment->getProject()->getName(), $environment->getName());
        $source === null || $source->isActive() || throw JobFailure::notReady(); // the production cell is still being set up
        if ($environment->getKind() === 'staging' && $source !== null) {
            $backup = $this->backups->take($source, 'clone: '.$environment->getName(), 'manual', $job, 'clone-backup');
            $this->cells->cell($environment, 'cell.clone', [
                'label' => $label,
                'from' => ['cell' => $source->cellId(), 'snapshotId' => $backup->getNexusdId()],
                'limits' => $environment->cellLimits(),
                'copyData' => $copyData,
            ], $job->step('cell.clone'), true);
            $this->cloneServices($source, $environment, $job);
        } else { // preview: an empty cell, no production data and no secrets
            $this->cells->cell($environment, 'cell.create', ['label' => $label, 'isolation' => $environment->getProject()->getIsolation()->value, 'limits' => $environment->cellLimits()], $job->step('cell.create'), true);
        }
        $environment->setStatus('active');
        $this->em->flush();
        $this->lifecycle->applyEgress($environment, $job->step('cell.egress.set'));
        $this->events->publish(
            'environment.created',
            ['project' => $environment->getProject()->getName(), 'environment' => $environment->getName(), 'kind' => $environment->getKind()],
            ['customerId' => $environment->customerId(), 'subscriptionId' => (string) $environment->subscriptionId(), 'projectId' => $environment->projectId(), 'environmentId' => $environment->getId()],
        );
    }

    /**
     * The clone's cell holds the services of the source under the same names; their rows are copied. Secrets are not: they
     * become `missing`. Databases get new credentials; services without missing secrets get their (public) environment.
     */
    public function cloneServices(Environment $source, Environment $target, Job $job): void
    {
        if ($this->em->getRepository(Service::class)->count(['environment' => $target]) > 0) {
            return; // retry
        }
        $copies = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $source], ['name' => 'ASC']) as $original) {
            $copy = new Service($target, $original->getName(), $original->getKind(), $original->getSpec());
            $copy->adoptWorkload($original->getWorkload());
            $copy->setStatus('stopped');
            $this->em->persist($copy);
            foreach ($this->env->list($original) as $var) {
                $this->cloneVariable($var, $copy);
            }
            if ($original->getCurrentDeploymentId() !== null) {
                $deployment = new Deployment($copy, $this->em->find(Deployment::class, $original->getCurrentDeploymentId())?->getRef());
                $deployment->finish('succeeded', $this->em->find(Deployment::class, $original->getCurrentDeploymentId())?->getRevision());
                $this->em->persist($deployment);
                $this->em->flush();
                $copy->setCurrentDeploymentId($deployment->getId());
            }
            $original->isDatabase() || $this->em->persist($this->addresses->automatic($copy)); // custom domains are not taken over
            $copies[] = [$original, $copy];
        }
        foreach ($this->env->environmentList($source) as $var) { // shared variables: plain values are copied, secrets arrive as `missing`
            $this->em->persist(new \App\Entity\EnvironmentVar($target, $var->getName(), $var->isSecret() ? '' : $var->getValue(), $var->isSecret(), $var->isSecret()));
        }
        $this->em->flush();

        foreach ($copies as [, $copy]) {
            $copy->isDatabase() && $this->renewDatabase($copy, $job);
        }
        foreach ($copies as [, $copy]) {
            if ($copy->isDatabase()) {
                $copy->setStatus('online');
            } elseif ($this->env->missing($copy) === []) {
                $this->cells->call($copy, 'workload.restart', ['env' => (object) $this->env->forDeploy($copy)], $job->step('restart:'.$copy->getId()));
                $copy->setStatus('online');
            } else {
                $this->cells->call($copy, 'workload.stop', [], $job->step('stop:'.$copy->getId())); // starts when the secrets are set
            }
        }
        $this->em->flush();
    }

    private function cloneVariable(EnvVar $var, Service $copy): void
    {
        $this->em->persist(match (true) {
            $var->isSecret() => new EnvVar($copy, $var->getName(), '', true, $var->isManaged(), $var->getAssignedTo(), true),
            default => new EnvVar($copy, $var->getName(), $var->getValue(), false, $var->isManaged(), $var->getAssignedTo()),
        });
    }

    /** The clone's database gets its own password; the source keeps its. */
    private function renewDatabase(Service $database, Job $job): void
    {
        $rotated = $this->cells->call($database, 'database.rotate_password', [], $job->step('rotate:'.$database->getId()));
        $database->setSecret($this->secrets->encrypt($rotated['password']));
        $this->env->setManaged($database, 'DB_PASSWORD', $rotated['password'], true);
        $database->setSpec(['passwordRotatedAt' => $rotated['rotatedAt']] + $database->getSpec());
        $this->em->flush();
    }

    /** The same cleanup as `purge` (cell, then rows), but without the retention period; marked first when needed. Audit `environment.purged` with actor and reason (visible to the customer). */
    private function purgeNow(Environment $environment, ?array $approval, string $reason, Job $job): void
    {
        $ids = ['customer' => $environment->customerId(), 'subscription' => (string) $environment->subscriptionId(), 'project' => $environment->projectId(), 'name' => $environment->getName(), 'id' => $environment->getId(), 'cell' => $environment->cellId()];
        $this->lifecycle->markForPurge($environment, $job);
        $this->lifecycle->purgeEnvironment($environment, $approval, $job, true);
        $this->removal->environment($environment);
        PurgeNow::audit($this->audit, $job->getActor(), 'environment.purged', $ids['cell'], $ids['name'], $reason, $ids['customer'], $ids['subscription'], $ids['project'], ['environmentId' => $ids['id']]);
    }

    private function purge(Environment $environment, ?array $approval, Job $job): void
    {
        $this->lifecycle->purgeEnvironment($environment, $approval, $job);
        $this->removal->environment($environment);
    }

    /**
     * Deploys the state (commit or image) of the services of staging/preview on the same-named services of production as
     * normal deployments with health check. Data and secrets are not touched.
     *
     * @param list<string> $serviceIds
     */
    private function promote(Environment $from, array $serviceIds, Job $job): void
    {
        $production = $this->em->getRepository(Environment::class)->findOneBy(['project' => $from->getProject(), 'kind' => 'production']) ?? throw new JobFailure('environment.not_ready');
        foreach (Promotion::pairs($this->em, $from, $production, $serviceIds) as ['source' => $source, 'target' => $target]) {
            $deployment = $this->em->getRepository(Deployment::class)->findOneBy(['service' => $target, 'trigger' => 'promote', 'jobId' => $job->getId()]);
            if ($deployment === null) {
                $current = $this->em->find(Deployment::class, (string) $source->getCurrentDeploymentId());
                $spec = $target->getSpec();
                $source->getKind() === 'app' && ($source->getSpec()['source']['type'] ?? '') === 'image' && $target->setSpec(['source' => $source->getSpec()['source']] + $spec);
                $deployment = new Deployment($target, $current?->getProvenance()['commit'] ?? $current?->getRef(), 'promote');
                $this->em->persist($deployment);
                $this->em->flush();
            }
            $this->runner->deploy($deployment, $job);
        }
        $this->events->publish(
            'environment.promoted',
            ['project' => $from->getProject()->getName(), 'environment' => $from->getName()],
            ['customerId' => $from->customerId(), 'subscriptionId' => (string) $from->subscriptionId(), 'projectId' => $from->projectId(), 'environmentId' => $from->getId()],
            'environment.promoted:'.$job->getId(),
        );
    }
}
