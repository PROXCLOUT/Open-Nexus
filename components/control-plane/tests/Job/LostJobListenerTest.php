<?php

declare(strict_types=1);

namespace App\Tests\Job;

use App\Entity\Job;
use App\Job\RunJob;
use App\Tests\ApiTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/** Real host 2026-12-03: a dropped job message left the project in "wird eingerichtet" for ever; such a job now fails with job.lost */
final class LostJobListenerTest extends ApiTestCase
{
    public function testAJobWhoseMessageIsGivenUpFailsInsteadOfRunningForEver(): void
    {
        $job = new Job('project.create', null, null, ['projectId' => 'x'], 'ops@example.test', null, 'minecraft');
        $job->start();
        $this->em->persist($job);
        $this->em->flush();
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);

        $retry = new WorkerMessageFailedEvent(new Envelope(new RunJob($job->getId())), 'test-receiver', new \LogicException("No action for job type 'project.create'"));
        $retry->setForRetry();
        $dispatcher->dispatch($retry);
        $this->em->clear();
        self::assertSame('running', $this->em->find(Job::class, $job->getId())->getStatus(), 'a retry keeps the job');

        $dispatcher->dispatch(new WorkerMessageFailedEvent(new Envelope(new RunJob($job->getId())), 'test-receiver', new \LogicException("No action for job type 'project.create'")));
        $this->em->clear();
        $lost = $this->em->find(Job::class, $job->getId());
        self::assertSame(['failed', 'job.lost'], [$lost->getStatus(), $lost->getErrorCode()]);
        self::assertStringContainsString('No action', $lost->getErrorParams()['reason']);
    }

    public function testALostProvisionJobTurnsTheSubscriptionIntoError(): void
    {
        $subscription = new \App\Entity\Subscription($this->customer('Demo'), $this->plan('Starter'), 'demo');
        $this->em->persist($subscription);
        $job = new Job('subscription.provision', null, $subscription->getId(), ['subscriptionId' => $subscription->getId()], 'ops@example.test', null, 'demo');
        $job->start();
        $this->em->persist($job);
        $this->em->flush();

        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent(new Envelope(new RunJob($job->getId())), 'test-receiver', new \LogicException('boom')));
        $this->em->clear();
        self::assertSame('error', $this->em->find(\App\Entity\Subscription::class, $subscription->getId())->getStatus());
    }

    public function testAFailingHookNeverEscapesTheListener(): void
    {
        $job = new Job('subscription.provision', null, null, ['subscriptionId' => 'missing'], 'ops@example.test', null, 'demo');
        $job->start();
        $this->em->persist($job);
        $this->em->flush();

        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent(new Envelope(new RunJob($job->getId())), 'test-receiver', new \LogicException('boom')));
        $this->em->clear();
        self::assertSame('job.lost', $this->em->find(Job::class, $job->getId())->getErrorCode());
    }
}
