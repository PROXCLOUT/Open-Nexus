<?php

declare(strict_types=1);

namespace App\Job;

use App\Entity\Job;
use App\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class JobQueue
{
    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus)
    {
    }

    /** @param array<string, mixed> $payload */
    public function enqueue(string $type, ?Project $project, string $actor, string $target, array $payload = []): Job
    {
        $job = new Job($type, $project?->getId(), $payload, $actor, $target);
        $this->em->persist($job);
        $this->em->flush();
        $this->bus->dispatch(new RunJob($job->getId()));

        return $job;
    }
}
