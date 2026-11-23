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
}
