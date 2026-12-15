<?php

declare(strict_types=1);

namespace App\Service;

use App\Backup\BackupTaker;
use App\Diagnosis\Diagnoser;
use App\Domain\DomainRouter;
use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\EnvVar;
use App\Entity\Job;
use App\Billing\StoreBilling;
use App\Entity\Service;
use App\Hosting\Ports\ServicePorts;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Security\Secrets;
use App\Store\LocalStore;
use App\Store\StoreScripts;
use App\Store\TemplateRuns;
use Doctrine\ORM\EntityManagerInterface;

/** Job types of a single service: create (first deployment or database setup), start, stop, restart, delete, document root of a website, password rotation. */
final readonly class ServiceJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private DeployRunner $deploy,
        private BackupTaker $backups,
        private DomainRouter $router,
        private EnvStore $env,
        private Secrets $secrets,
        private StoreBilling $storeBilling,
        private StoreScripts $scripts,
        private TemplateRuns $templateRuns,
        private LocalStore $local,
        private ServicePorts $ports,
        private \App\Audit\Audit $audit,
    ) {
    }

    public static function types(): array
    {
        return ['service.create', 'service.start', 'service.stop', 'service.restart', 'service.delete', 'service.document_root', 'service.web_settings', 'service.maintenance', 'database.rotate_password'];
    }

    public function run(Job $job): ?array
    {
        $service = $this->em->find(Service::class, $job->getPayload()['serviceId']) ?? throw new JobFailure('service.not_found');
        $service->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        return match ($job->getType()) {
            'service.create' => $this->create($service, $job),
            'service.start' => $this->setState($service, 'workload.start', 'online', $job),
            'service.stop' => $this->setState($service, 'workload.stop', 'stopped', $job),
            'service.restart' => $this->restart($service, $job),
            'service.delete' => $this->delete($service, $job),
            'service.document_root' => $this->documentRoot($service, $job),
            'service.web_settings' => $this->webSettings($service, $job),
            'service.maintenance' => $this->maintenance($service, $job),
            default => $this->rotatePassword($service, $job),
        };
    }

    public function failed(Job $job): void
    {
        $service = $this->em->find(Service::class, $job->getPayload()['serviceId'] ?? '');
        if ($job->getType() === 'service.create' && isset($job->getPayload()['serviceId'])) { // nobody pays for an install that failed
            $this->storeBilling->releaseFor('service', (string) $job->getPayload()['serviceId'], $job->getActor());
        }
        if ($service === null || $job->getType() !== 'service.create') {
            return;
        }
        $deployment = $this->em->getRepository(Deployment::class)->findOneBy(['service' => $service]);
        if ($deployment !== null) {
            $this->deploy->fail($deployment, $job->getErrorCode());
        } else {
            $service->setStatus('error');
            $service->setDiagnosis(Diagnoser::diagnose($job->getErrorCode() ?? 'internal.error', [], [], ['serviceId' => $service->getId(), 'environmentId' => $service->getEnvironment()->getId()]));
            $this->em->flush();
        }
    }

    /** The first deployment or database setup of a service, for a job that sets up several services (`stack.install`). @return array<string, mixed>|null */
    public function provision(Service $service, Job $job): ?array
    {
        return $this->create($service, $job);
    }

    /** @return array<string, mixed>|null */
    private function create(Service $service, Job $job): ?array
    {
        if ($service->isDatabase()) {
            return $this->createDatabase($service, $job);
        }
        $deployment = $this->em->getRepository(Deployment::class)->findOneBy(['service' => $service]);
        if ($deployment === null && ServiceSpec::isUpload($service)) {
            return null; // an uploaded app waits for its first archive: the wizard uploads it and creates the first deployment
        }
        if ($deployment === null) {
            $this->em->persist($deployment = new Deployment($service, null));
            $this->em->flush();
        }
        $this->deploy->deploy($deployment, $job);

        return null;
    }

    /**
     * New start directory of a website: `workload.restart` with `documentRoot` writes the Caddyfile of the cell again (no new revision, no redeploy).
     * A website that does not answer afterwards gets the old directory back (`service.document_root_failed`).
     *
     * @return array<string, mixed>
     */
    private function documentRoot(Service $service, Job $job): array
    {
        $service->getKind() === 'website' || throw new JobFailure('service.kind_invalid');
        $new = DocumentRoot::normalize((string) ($job->getPayload()['documentRoot'] ?? ''));
        $spec = $service->getSpec();
        $old = DocumentRoot::stored($spec['documentRoot'] ?? null);
        $service->getStatus() === 'online' || throw new JobFailure('service.not_running');
        $this->cells->call($service, 'workload.restart', ['documentRoot' => $new], $job->step('document-root'));
        $status = $this->cells->call($service, 'workload.status', [], $job->step('document-root:status'));
        if (($status['health'] ?? 'unknown') === 'unhealthy' || ($status['state'] ?? '') === 'failed') {
            $this->cells->call($service, 'workload.restart', ['documentRoot' => $old], $job->step('document-root:rollback'));

            throw new JobFailure('service.document_root_failed', ['documentRoot' => $new]);
        }
        $spec['documentRoot'] = $new;
        $service->setSpec($spec);
        $this->em->flush();

        return ['documentRoot' => $new, 'previous' => $old];
    }

    /** New web server settings: stored, then every domain of the service is routed again with them (`route.set` `options`); no restart. @return array<string, mixed> */
    private function webSettings(Service $service, Job $job): array
    {
        $web = $job->getPayload()['web'] ?? throw new JobFailure('service.kind_invalid');
        $service->setSpec(['web' => $web] + $service->getSpec());
        $this->em->flush();
        $this->router->syncService($service, $job);

        return ['domains' => $this->em->getRepository(Domain::class)->count(['service' => $service])];
    }

    /** Maintenance mode: the edge answers the service's domains with the maintenance default page instead of forwarding. @return array<string, mixed> */
    private function maintenance(Service $service, Job $job): array
    {
        $enabled = (bool) ($job->getPayload()['enabled'] ?? false);
        $service->setSpec(['maintenance' => $enabled] + $service->getSpec());
        $this->em->flush();
        $this->router->syncService($service, $job);

        return ['enabled' => $enabled];
    }

    /** The password is shown once, through `Job.result.secrets`, to the initiating user. @return array<string, mixed>|null */
    private function createDatabase(Service $service, Job $job): ?array
    {
        if ($service->getSecret() !== null) {
            return null; // retry after success: the password was handed out already
        }
        $spec = $service->getSpec();
        $created = $this->cells->call($service, 'database.create', [
            'label' => substr(preg_replace('/[^A-Za-z0-9 ._-]/', '', $service->getName()) ?? '', 0, 64), 'engine' => $spec['engine'], 'version' => $spec['version'], 'database' => $spec['databaseName'],
        ], $job->step('database.create'));

        $connection = ['host' => $created['host'], 'port' => $created['port'], 'database' => $created['database'], 'username' => $created['username']];
        $service->setSpec(['connection' => $connection] + $spec);
        $this->storePassword($service, $created['password']);
        foreach (['DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'], 'DB_NAME' => $connection['database'], 'DB_USER' => $connection['username']] as $key => $value) {
            $this->env->setManaged($service, $key, $value, false);
        }
        $service->setStatus('online');
        $job->setSecrets($this->secrets->encrypt(json_encode(['password' => $created['password']], JSON_THROW_ON_ERROR)));
        $this->em->flush();

        return $connection;
    }

    /** @return array<string, mixed>|null */
    private function rotatePassword(Service $service, Job $job): ?array
    {
        $service->isDatabase() || throw new JobFailure('service.kind_invalid');
        $rotated = $this->cells->call($service, 'database.rotate_password', [], $job->step('rotate'));
        $service->setSpec(['passwordRotatedAt' => $rotated['rotatedAt']] + $service->getSpec());
        $this->storePassword($service, $rotated['password']);
        $this->em->flush();

        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $service->getEnvironment()]) as $connected) {
            $connected->isDatabase() || $connected->getStatus() !== 'online' || $this->deploy->restartWithEnv($connected, $job);
        }
        $job->setSecrets($this->secrets->encrypt(json_encode(['password' => $rotated['password']], JSON_THROW_ON_ERROR)));

        return ['rotatedAt' => $rotated['rotatedAt']];
    }

    private function storePassword(Service $service, string $password): void
    {
        $service->setSecret($this->secrets->encrypt($password));
        $this->env->setManaged($service, 'DB_PASSWORD', $password, true);
    }

    /** @return array<string, mixed>|null */
    private function setState(Service $service, string $op, string $status, Job $job): ?array
    {
        $this->cells->call($service, $op, [], $job->step($op));
        $service->setStatus($status);
        $this->em->flush();

        return null;
    }

    /** Changed environment variables reach the service with the restart (`workload.restart` + `env`), no build. @return array<string, mixed>|null */
    private function restart(Service $service, Job $job): ?array
    {
        if ($service->isEnvDirty() && !$service->isDatabase()) {
            $this->deploy->restartWithEnv($service, $job);

            return null;
        }

        return $this->setState($service, 'workload.restart', 'online', $job);
    }

    /** @return array<string, mixed>|null */
    private function delete(Service $service, Job $job): ?array
    {
        return $this->remove($service, $job, true);
    }

    /**
     * Removes a service. `$backup: false` skips the safety snapshot: only for the rollback of a failed install, where the service never held data,
     * and for the reset of an environment (one snapshot of the whole cell was taken before). `$step` names the nexusd request: a job that removes
     * several services (reset) passes one per service.
     *
     * A service of a store template first runs the `uninstall` script of its installed version in the cell (ADR-0018; `$uninstall: false` only for the
     * rollback of an install that failed, where there is nothing to take apart). A failing or missing script never blocks the removal.
     *
     * @return array<string, mixed>|null
     */
    public function remove(Service $service, Job $job, bool $backup, string $step = 'delete', bool $uninstall = true): ?array
    {
        $environment = $service->getEnvironment();
        $backup && $this->backups->take($environment, 'pre-delete: '.$service->getName(), 'manual', $job, 'backup', $service);
        $uninstall && $service->isScriptTemplate() && $this->uninstall($service, $job);
        // the Node.js app of a stack runs the code the carrier's script built: without the carrier it has no purpose (and the uninstall script just took the code away)
        $appId = $service->getKind() === 'catalog' ? ($service->getSpec()['stack']['appId'] ?? null) : null;
        $app = is_string($appId) ? $this->em->find(Service::class, $appId) : null;
        if ($app !== null && $app->getStackParentId() === $service->getId()) {
            $addresses = $this->em->getRepository(Domain::class)->findBy(['service' => $app]);
            $this->remove($app, $job, false, $step.':app', uninstall: false);
            foreach ($addresses as $address) {
                $address->kind() === 'custom' || $this->em->remove($address); // the automatic address goes with the app, an own domain stays
            }
            $this->em->flush();
        }
        foreach ($this->em->getRepository(Domain::class)->findBy(['service' => $service]) as $domain) {
            $domain->routeTo(null); // domains stay, without a route
            $this->router->sync($domain, $job);
        }
        $this->ports->forget($service); // public ports first: the cell may be purged right after, and its address reused
        if (PrivateGit::isPrivate($service)) { // the deploy key goes with the service, also when nothing was deployed yet (ADR-0031)
            $this->cells->idempotent($service, 'git.key.delete', [], $job->step($step.':git-key'));
            $this->audit->record($job->getActor(), 'git_key.deleted', $service->getName(), ['reason' => 'service_deleted'], $service->getSubscription());
        }
        $service->isDatabase()
            ? $this->cells->idempotent($service, 'database.delete', [], $job->step($step))
            : $this->cells->idempotent($service, 'workload.delete', ['purgeData' => true], $job->step($step));

        $this->em->createQuery('DELETE '.Deployment::class.' d WHERE d.service = :s')->setParameter('s', $service)->execute();
        $this->em->createQuery('DELETE '.EnvVar::class.' e WHERE e.service = :s')->setParameter('s', $service)->execute();
        // children by hand: SQLite does not enforce ON DELETE CASCADE (an expired phpMyAdmin session of a deleted database once broke `nexus:reconcile` every run)
        $this->em->createQuery('DELETE '.\App\Entity\DatabaseAdminSession::class.' d WHERE d.service = :s')->setParameter('s', $service)->execute();
        $this->em->createQuery('DELETE '.\App\Entity\ProjectPackage::class.' p WHERE p.service = :s')->setParameter('s', $service)->execute();
        $serviceId = $service->getId();
        // members of a stack app that stay (app deleted alone) become independent services: no dead "gehört zu …" link
        $this->em->createQuery('UPDATE '.Service::class.' m SET m.stackParentId = NULL WHERE m.stackParentId = :id')->setParameter('id', $serviceId)->execute();
        $this->em->remove($service);
        $this->em->flush();
        $this->storeBilling->releaseFor('service', $serviceId, $job->getActor());

        return null;
    }

    /**
     * The `uninstall` script of the installed version, with the values of the install (and the stack's connection while the members still exist). The
     * data of the service is protected by the snapshot taken before; the script only takes the application apart. Whatever goes wrong here stands on
     * the job log (a failing script, an unreachable cell) or is ignored (an entry or version that is gone): the removal goes on (N1).
     */
    private function uninstall(Service $service, Job $job): void
    {
        if (!$service->getEnvironment()->isActive()) {
            return;
        }
        try {
            $version = (string) ($service->getSpec()['version'] ?? '');
            $content = $this->local->version((string) $service->getSpec()['catalogId'], $version)->getContent();
            if (($content['scripts']['uninstall'] ?? null) === null) {
                return;
            }
            $values = $this->templateRuns->environment($service, $content, $this->templateRuns->resolve($service, $content['inputs'], []));
            $this->scripts->runForService($service, $version, 'uninstall', $content, $values['env'], $values['secretKeys'], $values['secretValues'], $job);
        } catch (\Throwable) {
            // the failure of a step stands in the job log (JobLog::step); the removal is never held back by a script
        }
    }
}
