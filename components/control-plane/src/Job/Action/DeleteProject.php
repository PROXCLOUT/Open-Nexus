<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Entity\Project;
use App\Nexusd\NexusdClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'project.delete')]
final class DeleteProject extends AbstractAction
{
    public function __construct(EntityManagerInterface $em, private readonly NexusdClientInterface $nexusd)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $project = $this->em->find(Project::class, (string) $job->getProjectId());
        if ($project === null) {
            return; // already deleted
        }
        foreach ($project->getDomains() as $domain) {
            self::idempotent(fn () => $this->nexusd->call('route.delete', ['host' => $domain->getHostname()], self::requestId($job, 'rd:'.$domain->getId())));
        }
        self::idempotent(fn () => $this->nexusd->call('cell.delete', ['name' => $project->getSlug()], self::requestId($job, 'cell.delete')));
        $this->em->remove($project);
        $this->em->flush();
    }

    public function failed(Job $job): void
    {
        $this->project($job)->setStatus('error');
        $this->em->flush();
    }
}
