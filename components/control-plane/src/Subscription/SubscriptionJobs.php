<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Entity\Backup;
use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\EnvVar;
use App\Entity\HelpRequest;
use App\Entity\Job;
use App\Entity\Membership;
use App\Entity\Service;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\Webhook;
use App\Event\Events;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

/** Lifecycle of a subscription's cell: provision, delete, suspend, resume, plan and limit changes. */
final readonly class SubscriptionJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private CellLifecycle $lifecycle,
        private Events $events,
    ) {
    }

    public static function types(): array
    {
        return ['subscription.provision', 'subscription.delete', 'subscription.suspend', 'subscription.resume', 'subscription.change_plan', 'subscription.apply_limits'];
    }

    public function run(Job $job): ?array
    {
        $subscription = $this->em->find(Subscription::class, $job->getPayload()['subscriptionId']) ?? throw new JobFailure('subscription.not_found');

        match ($job->getType()) {
            'subscription.provision' => $this->provision($subscription, $job),
            'subscription.delete' => $this->delete($subscription, $job),
            'subscription.suspend' => $this->lifecycle->suspend($subscription, 'operator', $job),
            'subscription.resume' => $this->lifecycle->resume($subscription, $job),
            default => $this->applyLimits($subscription, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        $subscription = $this->em->find(Subscription::class, $job->getPayload()['subscriptionId']);
        if ($subscription !== null && $job->getType() === 'subscription.provision') {
            $subscription->setStatus('error');
            $this->em->flush();
        }
    }

    private function provision(Subscription $subscription, Job $job): void
    {
        if ($subscription->isActive()) {
            return;
        }
        $limits = $subscription->effectiveLimits();
        $this->cells->cell($subscription, 'cell.create', [
            'isolation' => $subscription->getIsolation()->value,
            'limits' => ['cpu' => $limits['cpu'], 'memoryMB' => $limits['memoryMB'], 'diskGB' => $limits['diskGB']],
        ], $job->step('cell.create'), true);
        $subscription->setStatus('active');
        $this->em->flush();
        $this->events->publish('subscription.created', ['subscription' => $subscription->getName()], ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()]);
    }

    /** Plan change or override change: new effective limits, then the cell restarts to take them (nexusd derives them at start). */
    private function applyLimits(Subscription $subscription, Job $job): void
    {
        $payload = $job->getPayload();
        if (isset($payload['planId'])) {
            $subscription->changePlan($this->em->find(ServicePlan::class, $payload['planId']) ?? throw new JobFailure('serviceplan.not_found'));
        } else {
            $subscription->setLimitOverrides($payload['overrides']);
        }
        $this->em->flush();
        if ($subscription->isActive()) {
            $this->cells->cell($subscription, 'cell.stop', [], $job->step('cell.stop'), true);
            $this->cells->cell($subscription, 'cell.start', [], $job->step('cell.start'), true);
        }
    }

    private function delete(Subscription $subscription, Job $job): void
    {
        foreach ($this->em->getRepository(Domain::class)->findBy(['subscription' => $subscription]) as $domain) {
            $this->cells->idempotent($subscription, 'route.delete', ['host' => $domain->getHostname()], $job->step('route.delete:'.$domain->getHostname()));
        }
        $this->cells->cell($subscription, 'cell.delete', [], $job->step('cell.delete'), true);

        $ids = ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()];
        $name = $subscription->getName();
        foreach ([
            Deployment::class => 'x WHERE x.service IN (SELECT s.id FROM '.Service::class.' s WHERE s.subscription = :sub)',
            EnvVar::class => 'x WHERE x.service IN (SELECT s.id FROM '.Service::class.' s WHERE s.subscription = :sub)',
            Domain::class => 'x WHERE x.subscription = :sub',
            Backup::class => 'x WHERE x.subscription = :sub',
            HelpRequest::class => 'x WHERE x.subscription = :sub',
            Membership::class => 'x WHERE x.subscription = :sub',
            Service::class => 'x WHERE x.subscription = :sub',
        ] as $class => $where) {
            $this->em->createQuery('DELETE '.$class.' '.$where)->setParameter('sub', $subscription)->execute();
        }
        $this->em->createQuery('DELETE '.Webhook::class.' w WHERE w.subscriptionId = :id')->setParameter('id', $subscription->getId())->execute();
        $this->em->remove($subscription);
        $this->em->flush();
        $this->events->publish('subscription.deleted', ['subscription' => $name], $ids);
    }
}
