<?php

declare(strict_types=1);

namespace App\Store\Stack;

use App\Billing\StoreBilling;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Service;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Job\JobQueue;
use App\Nexusd\NexusdException;
use App\Service\DeployRunner;
use App\Service\ServiceJobs;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The job chain of a stack install (ADR-0018, addendum "Stack"): `stack.install` sets up the services one after the other, each as a child job of
 * type `service.create` (progress and errors per service stay visible): the database, the website, then the template's own service whose install
 * script and health check run with the connection string built from the database credentials.
 *
 * A retry continues where it stopped (finished children are skipped, nexusd calls keep their request ids). When the chain fails for good, the
 * services this install created are removed again (a reused database is never touched) and the store charge is released.
 */
final readonly class StackJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private JobQueue $jobs,
        private ServiceJobs $services,
        private DeployRunner $runner,
        private StoreBilling $storeBilling,
        private LoggerInterface $logger,
        private JobLog $log,
    ) {
    }

    public static function types(): array
    {
        return ['stack.install'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        $carrier = $this->em->find(Service::class, $payload['serviceId']) ?? throw new JobFailure('service.not_found');
        $carrier->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        $created = $payload['createdIds'];
        // the app of a stack follows the carrier: its code is built by the install script of the carrier, then the app starts and the health check runs
        $appId = $payload['appId'] ?? null;
        $order = array_values(array_filter([$payload['databaseId'], $payload['websiteId'], $carrier->getId(), $appId], static fn (?string $id) => $id !== null && in_array($id, $created, true)));
        $done = [];
        foreach ($order as $id) {
            $service = $this->em->find(Service::class, $id) ?? throw new JobFailure('service.not_found');
            $child = $this->child($job, $service);
            if ($child->getStatus() !== 'succeeded') {
                $child->getStatus() === 'running' || $child->start(); // a fresh child is running already
                $this->em->flush();
                try {
                    $this->log->step($job, 'stack_service', null, $service->getKind().' '.$service->getName().' (child job '.$child->getId().')', fn () => $this->services->provision($service, $child));
                } catch (\Throwable $e) {
                    [$code, $params] = match (true) {
                        $e instanceof NexusdException => [$e->publicCode(), []],
                        $e instanceof JobFailure => [$e->errorCode, $e->params],
                        default => ['internal.error', []],
                    };
                    $child->retryLater($code, $params); // the final state is set by `failed` once the chain gives up
                    $this->log->adoptFailedRuns($job, $child);
                    $this->em->flush();

                    throw $e;
                }
                $child->succeed();
                $this->em->flush();
            }
            if ($id === $appId) { // the app answered its own check at the deploy; now the template's health check, as for every install
                $this->log->step($job, 'script_healthcheck', 'store.script.run', 'after the app start', fn () => $this->runner->stackHealthcheck($carrier, $job));
            }
            $done[] = ['serviceId' => $id, 'kind' => $service->getKind(), 'jobId' => $child->getId()];
        }

        return ['serviceId' => $carrier->getId(), 'databaseId' => $payload['databaseId'], 'websiteId' => $payload['websiteId'], 'steps' => $done] + ($appId === null ? [] : ['appId' => $appId]);
    }

    public function failed(Job $job): void
    {
        $payload = $job->getPayload();
        foreach ($this->em->getRepository(Job::class)->findBy(['parentJobId' => $job->getId()]) as $child) {
            $child->isFinished() || $child->fail($job->getErrorCode() ?? 'internal.error', $job->getErrorParams());
        }
        $this->em->flush();
        // the deployments, variables and addresses of the services are loaded in this unit of work and point at services that are about to be removed
        $this->em->clear();
        $this->storeBilling->releaseFor('service', (string) $payload['serviceId'], $job->getActor()); // nobody pays for an install that failed
        foreach (array_reverse($payload['createdIds']) as $id) {
            $service = $this->em->find(Service::class, $id);
            if ($service === null) {
                continue;
            }
            try {
                $this->rollback($service, $job);
            } catch (\Throwable $e) { // the node may be down: the service stays visible (error) so that the customer can delete it by hand
                $this->logger->warning('Stack rollback of service {service} failed: {message}', ['service' => $id, 'message' => $e->getMessage()]);
                $service->setStatus('error');
                $this->em->flush();
            }
        }
    }

    /** Removes a service of the stack with its automatic addresses (no safety snapshot: it never held customer data). */
    private function rollback(Service $service, Job $job): void
    {
        $domains = $this->em->getRepository(Domain::class)->findBy(['service' => $service]);
        $this->services->remove($service, $job, false, uninstall: false);
        foreach ($domains as $domain) {
            $domain->kind() === 'custom' || $this->em->remove($domain);
        }
        $this->em->flush();
    }

    /** The child job of a service: found again after a retry, so that its nexusd request ids stay the same. */
    private function child(Job $parent, Service $service): Job
    {
        $environment = $service->getEnvironment();
        $target = $environment->cellId().'/'.$service->getWorkload();
        $child = $this->em->getRepository(Job::class)->findOneBy(['parentJobId' => $parent->getId(), 'target' => $target]);
        if ($child === null) {
            $child = $this->jobs->track('service.create', $parent->getActor(), $target, ['serviceId' => $service->getId()], $environment, ['type' => 'service', 'id' => $service->getId()]);
            $child->setParentJobId($parent->getId());
            $this->em->flush();
        }

        return $child;
    }
}
