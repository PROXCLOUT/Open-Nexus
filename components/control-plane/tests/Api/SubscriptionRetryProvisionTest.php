<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** Real VPS 2026-12-03: a lost provision job left the subscription in "provisioning" for ever; it can be started again, or purged, once nothing runs for it. */
final class SubscriptionRetryProvisionTest extends ApiTestCase
{
    private function stuck(string $status, ?string $jobStatus = null, array $payload = []): Subscription
    {
        $subscription = $this->subscription($this->customer('Demo'), 'demo');
        $subscription->setStatus($status);
        if ($jobStatus !== null) {
            $job = new Job('subscription.provision', null, $subscription->getId(), ['subscriptionId' => $subscription->getId()] + $payload, 'ops@example.test', null, 'demo');
            $this->em->persist($job);
            $jobStatus === 'running' && $job->start();
            $jobStatus === 'failed' && $job->fail('job.lost', []);
        }
        $this->em->flush();

        return $subscription;
    }

    public function testRetryFromErrorProvisionsAgain(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $subscription = $this->stuck('error', 'failed');
        self::assertTrue($this->api('GET', "/subscriptions/{$subscription->getId()}", $operator)['canRetryProvision']);

        $job = $this->api('POST', "/subscriptions/{$subscription->getId()}/retry-provision", $operator);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status']);
        $view = $this->api('GET', "/subscriptions/{$subscription->getId()}", $operator);
        self::assertSame(['active', false, false], [$view['status'], $view['canRetryProvision'], $view['provisionStuck']]);

        $this->api('POST', "/subscriptions/{$subscription->getId()}/retry-provision", $operator);
        $this->assertProblem(409, 'subscription.not_ready');
    }

    public function testRetryKeepsTheInitialProjectOfTheOriginalJob(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $subscription = $this->stuck('provisioning', 'failed', ['initialProject' => ['name' => 'Erstes Projekt']]);
        self::assertTrue($this->api('GET', "/subscriptions/{$subscription->getId()}", $operator)['provisionStuck']);

        $this->api('POST', "/subscriptions/{$subscription->getId()}/retry-provision", $operator);
        self::assertSame(202, $this->statusCode());
        self::assertSame(1, $this->em->getRepository(Project::class)->count(['subscription' => $subscription]));
    }

    public function testWhileTheProvisionJobStillRunsNothingCanBeRestartedOrPurged(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $subscription = $this->stuck('provisioning', 'running');
        $id = $subscription->getId();
        self::assertSame([false, false], array_values(array_intersect_key($this->api('GET', "/subscriptions/{$id}", $operator), ['canRetryProvision' => 1, 'provisionStuck' => 1])));

        $this->api('POST', "/subscriptions/{$id}/retry-provision", $operator);
        $this->assertProblem(409, 'subscription.not_ready');
        $this->api('POST', "/subscriptions/{$id}/purge-now", $operator, ['confirm' => true, 'confirmName' => 'demo', 'reason' => 'Test run']);
        $this->assertProblem(409, 'subscription.not_ready');
    }

    public function testAStuckProvisioningCanBePurgedNow(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $subscription = $this->stuck('provisioning');
        $id = $subscription->getId();

        $this->api('POST', "/subscriptions/{$id}/purge-now", $operator, ['confirm' => true, 'confirmName' => 'demo', 'reason' => 'Einrichtung hing']);
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        $this->em->clear();
        self::assertNull($this->em->find(Subscription::class, $id));
    }

    public function testOnlyThoseWhoMayBookSubscriptionsCanRestart(): void
    {
        $dev = $this->user('dev@example.test');
        $subscription = $this->stuck('error', 'failed');
        $this->member($dev, $subscription, Role::Developer);

        $this->api('POST', "/subscriptions/{$subscription->getId()}/retry-provision", $dev);
        self::assertSame(403, $this->statusCode());
        self::assertSame('error', $this->em->find(Subscription::class, $subscription->getId())->getStatus());
    }
}
