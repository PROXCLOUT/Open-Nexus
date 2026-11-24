<?php

declare(strict_types=1);

namespace App\Job;

use App\Entity\Job;
use App\Entity\User;
use App\Nexusd\Actor;
use App\Security\InProject;
use App\Security\Scoped;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class JobQueue
{
    public const SYSTEM = 'system';

    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus, private Actor $nexusdActor)
    {
    }

    /**
     * @param User|string                          $actor    the initiating user, or "system" / "automation:<id>"
     * @param array<string, mixed>                 $payload
     * @param array{type: string, id: string}|null $resource affected or newly created resource (`Job.resource`)
     */
    public function enqueue(string $type, User|string $actor, string $target, array $payload = [], ?Scoped $scope = null, ?array $resource = null): Job
    {
        $job = new Job(
            $type,
            $scope?->customerId(),
            $scope?->subscriptionId(),
            $payload,
            $actor instanceof User ? $actor->getEmail() : $actor,
            $actor instanceof User ? $actor->getId() : null,
            $target,
            $resource,
            $scope instanceof InProject ? $scope->projectId() : null,
        );
        $job->setNexusdActor($this->nexusdActor->impersonation()); // a job of an acting support session stays "support obo customer" at the node (B-11)
        $this->em->persist($job);
        $this->em->flush();
        $this->bus->dispatch(new RunJob($job->getId()));

        return $job;
    }
}
