<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Nexusd\NexusdClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'project.provision')]
final class ProvisionProject extends AbstractAction
{
    private const LIMITS = ['cpu' => 2, 'memoryMB' => 2048, 'diskGB' => 20];

    public function __construct(EntityManagerInterface $em, private readonly NexusdClientInterface $nexusd)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $project = $this->project($job);
        self::idempotent(fn () => $this->nexusd->call('cell.create', [
            'name' => $project->getSlug(),
            'isolation' => $project->getIsolation()->value,
            'limits' => self::LIMITS,
        ], self::requestId($job, 'cell.create')));
        $project->setStatus('ready');
        $this->em->flush();
    }

    public function failed(Job $job): void
    {
        $this->project($job)->setStatus('error');
        $this->em->flush();
    }
}
