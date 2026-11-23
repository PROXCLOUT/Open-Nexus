<?php

declare(strict_types=1);

namespace App\Customer;

use App\Entity\Customer;
use App\Entity\Job;
use App\Entity\Membership;
use App\Entity\Subscription;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Subscription\CellLifecycle;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CustomerJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private CellLifecycle $cells, private Events $events)
    {
    }

    public static function types(): array
    {
        return ['customer.suspend', 'customer.resume', 'customer.delete'];
    }

    public function run(Job $job): ?array
    {
        $customer = $this->em->find(Customer::class, $job->getPayload()['customerId']) ?? throw new JobFailure('customer.not_found');
        $ids = ['customerId' => $customer->getId()];

        match ($job->getType()) {
            'customer.suspend' => $this->suspend($customer, $job, $ids),
            'customer.resume' => $this->resume($customer, $job, $ids),
            default => $this->delete($customer),
        };

        return null;
    }

    public function failed(Job $job): void
    {
    }

    /** @param array<string, string> $ids */
    private function suspend(Customer $customer, Job $job, array $ids): void
    {
        $customer->setSuspended(true);
        $this->em->flush();
        foreach ($this->em->getRepository(Subscription::class)->findBy(['customer' => $customer]) as $subscription) {
            $this->cells->suspend($subscription, 'customer', $job);
        }
        $this->events->publish('customer.suspended', ['customer' => $customer->getName()], $ids, 'customer.suspended:'.$job->getId());
    }

    /** Only subscriptions that the customer suspension stopped come back; individually suspended ones stay suspended. @param array<string, string> $ids */
    private function resume(Customer $customer, Job $job, array $ids): void
    {
        $customer->setSuspended(false);
        $this->em->flush();
        foreach ($this->em->getRepository(Subscription::class)->findBy(['customer' => $customer, 'suspendedBy' => 'customer']) as $subscription) {
            $this->cells->resume($subscription, $job);
        }
        $this->events->publish('customer.resumed', ['customer' => $customer->getName()], $ids, 'customer.resumed:'.$job->getId());
    }

    private function delete(Customer $customer): void
    {
        $this->em->createQuery('DELETE '.Membership::class.' m WHERE m.customer = :c')->setParameter('c', $customer)->execute();
        $this->em->remove($customer);
        $this->em->flush();
    }
}
