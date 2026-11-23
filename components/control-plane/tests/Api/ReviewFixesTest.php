<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Job;
use App\Entity\Membership;
use App\Entity\User;
use App\Job\RunJob;
use App\Nexusd\NexusdException;
use App\Tests\ApiTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class ReviewFixesTest extends ApiTestCase
{
    public function testReservedHostnamesAreRejected(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php']);

        foreach (['nexus.localhost', 'admin.nexus.localhost', 'Other.Shop.NEXUS.localhost'] as $hostname) {
            $problem = $this->api('POST', '/projects/'.$project->getId().'/domains', $user, ['hostname' => $hostname, 'siteId' => $site['id']]);
            self::assertSame(422, $this->statusCode(), $hostname);
            self::assertSame('domain.reserved', $problem['code']);
        }

        $this->api('POST', '/projects/'.$project->getId().'/domains', $user, ['hostname' => 'shop.example.com', 'siteId' => $site['id']]);
        self::assertSame(201, $this->statusCode());
    }

    public function testNexusdErrorsNeverBecomeClientStatuses(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php']);

        $this->nexusd->failures['workload.logs'] = new NexusdException('auth.unauthorized', 401);
        $problem = $this->api('GET', '/sites/'.$site['id'].'/logs', $user);
        self::assertSame(502, $this->statusCode());
        self::assertSame('nexusd.error', $problem['code']);
        self::assertSame('auth.unauthorized', $problem['params']['code']);

        $this->nexusd->failures['workload.logs'] = new NexusdException('cell.not_found', 404);
        self::assertSame('cell.not_found', $this->api('GET', '/sites/'.$site['id'].'/logs', $user)['code']);
        self::assertSame(404, $this->statusCode());
    }

    public function testCrashingJobEndsFailedAndSiteIsNotStuck(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php']);
        $this->nexusd->failures['workload.deploy'] = new \RuntimeException('boom');

        $this->api('POST', '/sites/'.$site['id'].'/deployments', $user);
        self::assertSame(500, $this->statusCode()); // sync transport surfaces the first failed attempt
        $job = $this->em->getRepository(Job::class)->findOneBy(['type' => 'site.deploy']);
        self::assertSame('queued', $job->toArray()['status']); // a retry is pending

        for ($attempt = 1; $attempt < Job::MAX_ATTEMPTS; ++$attempt) { // what the worker does on redelivery
            try {
                static::getContainer()->get(MessageBusInterface::class)->dispatch(new RunJob($job->getId()));
            } catch (\Throwable) {
            }
        }

        $failed = $this->api('GET', '/jobs/'.$job->getId(), $user);
        self::assertSame('failed', $failed['status']);
        self::assertSame('internal.error', $failed['error']['code']);
        self::assertSame('error', $this->api('GET', '/sites/'.$site['id'], $user)['status']);
        self::assertSame('failed', $this->api('GET', '/sites/'.$site['id'].'/deployments', $user)[0]['status']);
    }

    public function testLoginIsRateLimited(): void
    {
        $this->user('kunde@example.test');
        for ($i = 0; $i < 5; ++$i) {
            $this->api('POST', '/auth/login', null, ['email' => 'kunde@example.test', 'password' => 'wrong']);
            self::assertSame(401, $this->statusCode());
        }

        $problem = $this->api('POST', '/auth/login', null, ['email' => 'kunde@example.test', 'password' => 'pw']);
        self::assertSame(429, $this->statusCode());
        self::assertSame('auth.too_many_attempts', $problem['code']);
    }

    public function testLogoutAndPasswordChangeRevokeTokens(): void
    {
        $user = $this->user('kunde@example.test');
        $bearer = static fn (string $token) => ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $first = $this->api('POST', '/auth/login', null, ['email' => 'kunde@example.test', 'password' => 'pw'])['token'];
        $second = $this->api('POST', '/auth/login', null, ['email' => 'kunde@example.test', 'password' => 'pw'])['token'];

        $this->api('POST', '/auth/logout', null, [], $bearer($first));
        self::assertSame(204, $this->statusCode());
        $this->api('GET', '/me', null, [], $bearer($first));
        self::assertSame(401, $this->statusCode());
        $this->api('GET', '/me', null, [], $bearer($second));
        self::assertSame(200, $this->statusCode());

        $this->em->find(User::class, $user->getId())->setPasswordHash('changed'); // the kernel reset detached the original instance
        $this->em->flush();
        $this->api('GET', '/me', null, [], $bearer($second));
        self::assertSame(401, $this->statusCode());
    }

    public function testOnlyHttpsAndSshGitUrlsAreAccepted(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);

        $problem = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php', 'gitUrl' => 'file:///etc']);
        self::assertSame(422, $this->statusCode());
        self::assertSame(['field' => 'gitUrl', 'reason' => 'scheme'], $problem['params']);

        $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php', 'gitUrl' => 'https://example.com/a.git']);
        self::assertSame(201, $this->statusCode());
    }

    public function testJobOfAnotherProjectIsNotVisibleEvenToItsActor(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->api('POST', '/projects', $user, ['name' => 'Shop']);
        $jobId = $this->api('GET', '/jobs', $user)[0]['id'];
        self::assertSame($jobId, $this->api('GET', '/jobs/'.$jobId, $user)['id']);

        $stranger = $this->user('fremd@example.test');
        $this->api('GET', '/jobs/'.$jobId, $stranger);
        self::assertSame(404, $this->statusCode());

        foreach ($this->em->getRepository(Membership::class)->findAll() as $membership) { // actor leaves the project
            $this->em->remove($membership);
        }
        $this->em->flush();
        $this->em->clear();
        $this->api('GET', '/jobs/'.$jobId, $user);
        self::assertSame(404, $this->statusCode());
        unset($project);
    }
}
