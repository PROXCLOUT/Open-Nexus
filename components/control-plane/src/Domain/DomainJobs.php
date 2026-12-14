<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\Domain;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DomainJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private DomainVerifier $verifier, private DomainRouter $router, private DomainRenamer $renamer, private \App\Service\DeployRunner $runner)
    {
    }

    public static function types(): array
    {
        return ['domain.verify', 'domain.route', 'domain.delete', 'domain.rename'];
    }

    public function run(Job $job): ?array
    {
        $domain = $this->em->find(Domain::class, $job->getPayload()['domainId']) ?? throw new JobFailure('domain.not_found');
        $domain->getEnvironment()->getStatus() === 'provisioning' && throw JobFailure::notReady();

        if ($job->getType() === 'domain.rename') {
            return $this->renamer->run($domain, $job);
        }

        if ($job->getType() === 'domain.verify') {
            return $this->verifier->diagnose($domain, $job->getActor()); // `status` and the reason why the proof is missing: the wizard shows it
        }
        match ($job->getType()) {
            'domain.route' => $this->route($domain, $job),
            default => $this->delete($domain, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        if ($job->getType() === 'domain.route' && ($domain = $this->em->find(Domain::class, $job->getPayload()['domainId'])) !== null) {
            $domain->setCertificate('failed');
            $this->em->flush();
        }
    }

    private function route(Domain $domain, Job $job): void
    {
        $this->router->sync($domain, $job);
        // the primary address of an uploaded Node.js app is part of its environment (PUBLIC_URL): the app follows it
        $service = $domain->getService();
        $service === null || $this->runner->followAddress($service, $job);
    }

    private function delete(Domain $domain, Job $job): void
    {
        $domain->routeTo(null);
        $this->router->sync($domain, $job); // removes the route
        $this->em->remove($domain);
        $this->em->flush();
    }
}
