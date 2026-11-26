<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Membership;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** Subscription rename, members, limit overrides, security settings: foreign customer 404, missing capability 403, happy path. */
final class SubscriptionAuthzTest extends ApiTestCase
{
    private User $operator;
    private User $owner;
    private User $other;
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->user('op@example.test', operator: true);
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->subscription = $this->subscription($this->customer('Alpha', $this->owner), 'alpha');
        $this->customer('Beta', $this->other);
    }

    public function testRenameNeedsAccessToTheSubscription(): void
    {
        $id = $this->subscription->getId();
        $this->api('PATCH', '/subscriptions/'.$id, $this->other, ['name' => 'Gekapert']);
        self::assertSame(404, $this->statusCode());
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->subscription, Role::Developer);
        $this->em->getRepository(Membership::class)->findOneBy(['user' => $dev])->activate();
        $this->em->flush();
        $this->api('PATCH', '/subscriptions/'.$id, $dev, ['name' => 'Gekapert']);
        $this->assertProblem(403, 'auth.forbidden');
        $renamed = $this->api('PATCH', '/subscriptions/'.$id, $this->owner, ['name' => 'Neuer Name']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('Neuer Name', $renamed['name']);
    }

    public function testMembersLifecycleAndIsolation(): void
    {
        $id = $this->subscription->getId();
        $dev = $this->user('dev@example.test'); // a member who signs in
        $this->member($dev, $this->subscription, Role::Developer);
        $added = $this->api('POST', '/subscriptions/'.$id.'/members', $this->owner, ['email' => 'guest@example.test', 'role' => 'developer']);
        self::assertSame(201, $this->statusCode(), json_encode($added));
        $guest = $this->em->getRepository(User::class)->findOneBy(['email' => 'guest@example.test']);

        self::assertSame(2, $this->api('GET', '/subscriptions/'.$id.'/members', $this->owner)['total']);
        self::assertSame('editor', $this->api('PATCH', '/subscriptions/'.$id.'/members/'.$dev->getId(), $this->owner, ['role' => 'editor'])['role']);

        // the member himself must not manage the team; a stranger does not even see the subscription
        $this->api('GET', '/subscriptions/'.$id.'/members', $dev);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', '/subscriptions/'.$id.'/members', $dev, ['email' => 'x@example.test', 'role' => 'developer']);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', '/subscriptions/'.$id.'/members/'.$dev->getId(), $dev, ['role' => 'owner']);
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', '/subscriptions/'.$id.'/members/'.$guest->getId(), $dev);
        self::assertSame(403, $this->statusCode());
        foreach ([['GET', ''], ['POST', ''], ['PATCH', '/'.$dev->getId()], ['DELETE', '/'.$dev->getId()]] as [$method, $suffix]) {
            $this->api($method, '/subscriptions/'.$id.'/members'.$suffix, $this->other, ['email' => 'y@example.test', 'role' => 'developer']);
            self::assertSame(404, $this->statusCode(), $method.$suffix);
        }

        $this->api('DELETE', '/subscriptions/'.$id.'/members/'.$guest->getId(), $this->owner);
        self::assertSame(204, $this->statusCode());
        $this->api('DELETE', '/subscriptions/'.$id.'/members/'.$guest->getId(), $this->owner);
        $this->assertProblem(404, 'member.not_found');
    }

    public function testLimitOverridesAreOperatorOnly(): void
    {
        $id = $this->subscription->getId();
        $this->api('PUT', '/subscriptions/'.$id.'/limit-overrides', $this->owner, ['overrides' => ['maxServices' => 50]]);
        $this->assertProblem(403, 'auth.forbidden');
        $this->api('PUT', '/subscriptions/'.$id.'/limit-overrides', $this->other, ['overrides' => ['maxServices' => 50]]);
        self::assertSame(403, $this->statusCode());
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        $this->api('PUT', '/subscriptions/'.$id.'/limit-overrides', $tech, ['overrides' => ['maxServices' => 50]]);
        self::assertSame(403, $this->statusCode(), 'Techniker hold no subscription.limits');
        $this->api('PUT', '/subscriptions/'.$id.'/limit-overrides', $this->operator, ['overrides' => ['maxServices' => 50], 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame(50, $this->em->find(Subscription::class, $id)->getLimitOverrides()['maxServices']);
    }

    public function testSecuritySettingsAreScopedToTheOwnSubscription(): void
    {
        $id = $this->subscription->getId();
        $settings = $this->api('GET', '/subscriptions/'.$id.'/security-settings', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertArrayHasKey('mfaRequirement', $settings);
        $this->api('GET', '/subscriptions/'.$id.'/security-settings', $this->other);
        self::assertSame(404, $this->statusCode());
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->subscription, Role::Developer);
        $this->api('GET', '/subscriptions/'.$id.'/security-settings', $dev);
        self::assertSame(403, $this->statusCode(), 'only owners and admins manage security settings');
    }
}
