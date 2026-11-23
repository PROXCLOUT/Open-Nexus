<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Domain;
use App\Entity\Job;
use App\Job\JobFailure;
use App\Nexusd\NexusdClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'domain.attach')]
final class AttachDomain extends AbstractAction
{
    private const WORKLOAD_PORT = 8080;

    public function __construct(EntityManagerInterface $em, private readonly NexusdClientInterface $nexusd)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $project = $this->readyProject($job);
        $domain = $this->domain($job);
        if (!$domain->isVerified()) {
            return; // routed only after the ownership proof (see DomainVerifier)
        }

        $route = $this->nexusd->call('route.set', ['host' => $domain->getHostname(), 'cell' => $project->getSlug(), 'port' => self::WORKLOAD_PORT], self::requestId($job, 'route.set'));
        $domain->setCertificate(($route['tls'] ?? 'pending') === 'active' ? 'active' : 'pending');
        $this->em->flush();
    }

    public function failed(Job $job): void
    {
        $this->domain($job)->setCertificate('failed');
        $this->em->flush();
    }

    private function domain(Job $job): Domain
    {
        return $this->em->find(Domain::class, $job->getPayload()['domainId']) ?? throw new JobFailure('domain.not_found');
    }
}
