<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Project\SnapshotTaker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'snapshot.create')]
final class CreateSnapshot extends AbstractAction
{
    public function __construct(EntityManagerInterface $em, private readonly SnapshotTaker $snapshots)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $this->snapshots->take($this->readyProject($job), $job->getPayload()['label'], 'manual', $job);
    }
}
