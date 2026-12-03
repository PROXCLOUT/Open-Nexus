<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Isolation;
use App\Entity\Job;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;

/** Booking a service plan for a customer: validation and the provisioning job. A subscription is no cell; projects bring the cells. */
final readonly class Subscriptions
{
    public function __construct(private EntityManagerInterface $em, private JobQueue $jobs)
    {
    }

    /**
     * Creates the subscription (status `provisioning`) and enqueues `subscription.provision`.
     *
     * @param array<string, mixed>|null $initialProject `ProjectInput` of the first project, created once the subscription is active
     *
     * @throws ProblemException 409 customer.suspended
     */
    public function create(Customer $customer, ServicePlan $plan, string $name, ?Isolation $isolation, ?array $initialProject, User|string $actor): Job
    {
        $customer->isSuspended() && throw ProblemException::conflict('customer.suspended');

        $subscription = new Subscription($customer, $plan, $name, $isolation ?? $plan->getIsolation());
        $this->em->persist($subscription);
        $this->em->flush();

        return $this->jobs->enqueue(
            'subscription.provision',
            $actor,
            $subscription->getName(),
            ['subscriptionId' => $subscription->getId()] + ($initialProject === null ? [] : ['initialProject' => $initialProject]),
            $subscription,
            ['type' => 'subscription', 'id' => $subscription->getId()],
        );
    }

    /** `provisioning` without a provision job that is still queued or running: its job was lost (worker gave it up), nothing will finish it. */
    public function provisionStuck(Subscription $subscription): bool
    {
        return $subscription->getStatus() === 'provisioning' && $this->provisionJobs($subscription, ['queued', 'running'], 1) === [];
    }

    /** Restart of the provisioning is offered for `error` and for a stuck `provisioning`. */
    public function canRetryProvision(Subscription $subscription): bool
    {
        return $subscription->getStatus() === 'error' || $this->provisionStuck($subscription);
    }

    /**
     * Sets the subscription back to `provisioning` and enqueues `subscription.provision` again with the payload of the original job (initial project included).
     *
     * @throws ProblemException 409 subscription.not_ready
     */
    public function retryProvision(Subscription $subscription, User $actor): Job
    {
        $this->canRetryProvision($subscription) || throw ProblemException::conflict('subscription.not_ready');
        $original = $this->provisionJobs($subscription, ['queued', 'running', 'succeeded', 'failed'], 1)[0] ?? null;
        $initial = $original?->getPayload()['initialProject'] ?? null;
        $subscription->setStatus('provisioning');
        $this->em->flush();

        return $this->jobs->enqueue(
            'subscription.provision',
            $actor,
            $subscription->getName(),
            ['subscriptionId' => $subscription->getId()] + ($initial === null ? [] : ['initialProject' => $initial]),
            $subscription,
            ['type' => 'subscription', 'id' => $subscription->getId()],
        );
    }

    /**
     * @param list<string> $statuses
     *
     * @return list<Job> newest first
     */
    private function provisionJobs(Subscription $subscription, array $statuses, int $limit): array
    {
        return $this->em->createQueryBuilder()->select('j')->from(Job::class, 'j')
            ->where('j.type = :type AND j.subscriptionId = :sub AND j.status IN (:statuses)')
            ->setParameter('type', 'subscription.provision')->setParameter('sub', $subscription->getId())->setParameter('statuses', $statuses)
            ->orderBy('j.createdAt', 'DESC')->addOrderBy('j.id', 'DESC')->setMaxResults($limit)
            ->getQuery()->getResult();
    }
}
