<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Event\Events;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

/** Suspending and resuming a subscription's cell (used by the subscription and customer jobs). */
final readonly class CellLifecycle
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Events $events)
    {
    }

    /** @param string $by operator|customer */
    public function suspend(Subscription $subscription, string $by, Job $job): void
    {
        if (!$subscription->isActive()) {
            return; // suspended already (retry), or not running at all
        }
        foreach ($this->em->getRepository(Service::class)->findBy(['subscription' => $subscription]) as $service) {
            $service->setRunningBeforeSuspend($service->getStatus() === 'online');
            $service->getStatus() === 'online' && $service->setStatus('stopped');
        }
        $this->cells->cell($subscription, 'cell.stop', [], $job->step('cell.stop:'.$this->cells->name($subscription)), true);
        $subscription->suspend($by);
        $this->em->flush();
        $by === 'customer' || $this->events->publish('subscription.suspended', ['subscription' => $subscription->getName()], $this->ids($subscription));
    }

    public function resume(Subscription $subscription, Job $job): void
    {
        if (!$subscription->isSuspended()) {
            return;
        }
        $this->cells->cell($subscription, 'cell.start', [], $job->step('cell.start:'.$this->cells->name($subscription)), true);
        foreach ($this->em->getRepository(Service::class)->findBy(['subscription' => $subscription]) as $service) {
            if ($service->wasRunningBeforeSuspend()) {
                $this->cells->call($subscription, 'workload.start', ['service' => $service->getName()], $job->step($service->getId().':start'));
                $service->setStatus('online');
                $service->setRunningBeforeSuspend(false);
            }
        }
        $subscription->resume();
        $this->em->flush();
        $this->events->publish('subscription.resumed', ['subscription' => $subscription->getName()], $this->ids($subscription));
    }

    /** @return array<string, string> */
    private function ids(Subscription $subscription): array
    {
        return ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()];
    }
}
