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
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class JobQueue
{
    public const SYSTEM = 'system';

    /** @var array{parent: string, delay: int}|null jobs started by the code run in `asChildOf` belong to a bulk operation and may be delayed (staggered) */
    private ?array $ambient = null;

    public function __construct(private readonly EntityManagerInterface $em, private readonly MessageBusInterface $bus, private readonly Actor $nexusdActor)
    {
    }

    /**
     * Runs an existing single action (a controller method) so that every job it enqueues becomes a child of `$parentJobId`, started `$delaySeconds` later.
     *
     * @template T
     *
     * @param \Closure(): T $action
     *
     * @return T
     */
    public function asChildOf(string $parentJobId, int $delaySeconds, \Closure $action): mixed
    {
        $this->ambient = ['parent' => $parentJobId, 'delay' => $delaySeconds];
        try {
            return $action();
        } finally {
            $this->ambient = null;
        }
    }

    /**
     * @param User|string                          $actor    the initiating user, or "system" / "automation:<id>"
     * @param array<string, mixed>                 $payload
     * @param array{type: string, id: string}|null $resource affected or newly created resource (`Job.resource`)
     */
    public function enqueue(string $type, User|string $actor, string $target, array $payload = [], ?Scoped $scope = null, ?array $resource = null, ?string $parentJobId = null, int $delaySeconds = 0): Job
    {
        $parentJobId ??= $this->ambient['parent'] ?? null;
        $delaySeconds = $delaySeconds > 0 ? $delaySeconds : ($this->ambient['delay'] ?? 0);
        $this->ambient = null; // one action starts one job; jobs started while that job runs (synchronous transport) are no children
        $job = $this->create($type, $actor, $target, $payload, $scope, $resource);
        $job->setParentJobId($parentJobId);
        $this->em->persist($job);
        $this->em->flush();
        $this->bus->dispatch(new RunJob($job->getId()), $delaySeconds > 0 ? [new DelayStamp($delaySeconds * 1000)] : []);

        return $job;
    }

    /**
     * A parent job that no worker runs: it stays `running` while its child jobs work and is closed by whoever watches them (bulk operations).
     *
     * @param array<string, mixed>                 $payload
     * @param array{type: string, id: string}|null $resource
     */
    public function track(string $type, User|string $actor, string $target, array $payload = [], ?Scoped $scope = null, ?array $resource = null): Job
    {
        $job = $this->create($type, $actor, $target, $payload, $scope, $resource);
        $job->start();
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /** @param array<string, mixed> $payload @param array{type: string, id: string}|null $resource */
    private function create(string $type, User|string $actor, string $target, array $payload, ?Scoped $scope, ?array $resource): Job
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

        return $job;
    }
}
