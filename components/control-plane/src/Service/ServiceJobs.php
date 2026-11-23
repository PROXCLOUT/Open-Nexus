<?php

declare(strict_types=1);

namespace App\Service;

use App\Backup\BackupTaker;
use App\Domain\DomainRouter;
use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\EnvVar;
use App\Entity\Job;
use App\Entity\Service;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/** Job types of a single service: create (first deployment or database setup), start, stop, restart, delete, password rotation. */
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
    ) {
    }

    public static function types(): array
    {
        return ['service.create', 'service.start', 'service.stop', 'service.restart', 'service.delete', 'database.rotate_password'];
    }

    public function run(Job $job): ?array
    {
        $service = $this->em->find(Service::class, $job->getPayload()['serviceId']) ?? throw new JobFailure('service.not_found');
        $service->getSubscription()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        return match ($job->getType()) {
            'service.create' => $this->create($service, $job),
            'service.start' => $this->setState($service, 'workload.start', 'online', $job),
            'service.stop' => $this->setState($service, 'workload.stop', 'stopped', $job),
            'service.restart' => $this->restart($service, $job),
            'service.delete' => $this->delete($service, $job),
            default => $this->rotatePassword($service, $job),
        };
    }

    public function failed(Job $job): void
    {
        $service = $this->em->find(Service::class, $job->getPayload()['serviceId'] ?? '');
        if ($service === null || $job->getType() !== 'service.create') {
            return;
        }
        $deployment = $this->em->getRepository(Deployment::class)->findOneBy(['service' => $service]);
        if ($deployment !== null) {
            $this->deploy->fail($deployment, $job->getErrorCode());
        } else {
            $service->setStatus('error');
            $this->em->flush();
        }
    }

    /** @return array<string, mixed>|null */
    private function create(Service $service, Job $job): ?array
    {
        if ($service->isDatabase()) {
            return $this->createDatabase($service, $job);
        }
        $deployment = $this->em->getRepository(Deployment::class)->findOneBy(['service' => $service]);
        if ($deployment === null) {
            $this->em->persist($deployment = new Deployment($service, null));
            $this->em->flush();
        }
        $this->deploy->deploy($deployment, $job);

        return null;
    }

    /** The password is shown once, through `Job.result.secrets`, to the initiating user. @return array<string, mixed>|null */
    private function createDatabase(Service $service, Job $job): ?array
    {
        if ($service->getSecret() !== null) {
            return null; // retry after success: the password was handed out already
        }
        $spec = $service->getSpec();
        $created = $this->cells->call($service->getSubscription(), 'database.create', [
            'service' => $service->getName(), 'engine' => $spec['engine'], 'version' => $spec['version'], 'database' => $spec['databaseName'],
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
        $rotated = $this->cells->call($service->getSubscription(), 'database.rotate_password', ['service' => $service->getName()], $job->step('rotate'));
        $service->setSpec(['passwordRotatedAt' => $rotated['rotatedAt']] + $service->getSpec());
        $this->storePassword($service, $rotated['password']);
        $this->em->flush();

        foreach ($this->em->getRepository(Service::class)->findBy(['subscription' => $service->getSubscription()]) as $connected) {
            $connected->isDatabase() || $connected->getStatus() !== 'online' || $this->deploy->redeployInPlace($connected, $job);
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
        $this->cells->call($service->getSubscription(), $op, ['service' => $service->getName()], $job->step($op));
        $service->setStatus($status);
        $this->em->flush();

        return null;
    }

    /** @return array<string, mixed>|null */
    private function restart(Service $service, Job $job): ?array
    {
        if ($service->isEnvDirty() && !$service->isDatabase()) {
            $this->deploy->redeployInPlace($service, $job);

            return null;
        }

        return $this->setState($service, 'workload.restart', 'online', $job);
    }

    /** @return array<string, mixed>|null */
    private function delete(Service $service, Job $job): ?array
    {
        $subscription = $service->getSubscription();
        $this->backups->take($subscription, 'pre-delete: '.$service->getName(), 'manual', $job, 'backup');
        foreach ($this->em->getRepository(Domain::class)->findBy(['service' => $service]) as $domain) {
            $domain->routeTo(null); // domains stay, without a route
            $this->router->sync($domain, $job);
        }
        $service->isDatabase()
            ? $this->cells->idempotent($subscription, 'database.delete', ['service' => $service->getName()], $job->step('delete'))
            : $this->cells->idempotent($subscription, 'workload.delete', ['service' => $service->getName(), 'purgeData' => true], $job->step('delete'));

        $this->em->createQuery('DELETE '.Deployment::class.' d WHERE d.service = :s')->setParameter('s', $service)->execute();
        $this->em->createQuery('DELETE '.EnvVar::class.' e WHERE e.service = :s')->setParameter('s', $service)->execute();
        $this->em->remove($service);
        $this->em->flush();

        return null;
    }
}
