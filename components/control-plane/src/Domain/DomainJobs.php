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
    public function __construct(private EntityManagerInterface $em, private DomainVerifier $verifier, private DomainRouter $router, private DomainRenamer $renamer)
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

        match ($job->getType()) {
            'domain.verify' => $this->verifier->check($domain, $job->getActor()),
            'domain.route' => $this->router->sync($domain, $job),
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

    private function delete(Domain $domain, Job $job): void
    {
        $domain->routeTo(null);
        $this->router->sync($domain, $job); // removes the route
        $this->em->remove($domain);
        $this->em->flush();
    }
}
