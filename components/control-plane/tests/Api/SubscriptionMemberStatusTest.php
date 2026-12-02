<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Security\Role;
use App\Tests\ApiTestCase;

/** The team of a subscription: person detail with sign-in state, deactivate and reactivate (same rules as the customer people). */
final class SubscriptionMemberStatusTest extends ApiTestCase
{
    public function testDetailDeactivateAndReactivate(): void
    {
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $customer = $this->customer('Demo', $owner);
        $subscription = $this->subscription($customer, 'demo');
        $this->member($dev, $subscription, Role::Developer);
        $path = "/subscriptions/{$subscription->getId()}/members/{$dev->getId()}";
        $this->authenticator($dev);
        $this->login($dev);

        $detail = $this->api('GET', $path, $owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['developer', 'active', 1], [$detail['role'], $detail['status'], $detail['security']['passkeys']]);
        self::assertNotNull($detail['security']['lastLoginAt']);

        self::assertCount(1, $this->items('/subscriptions', $dev));
        $off = $this->api('PATCH', $path, $owner, ['status' => 'disabled']);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertSame(['developer', 'disabled'], [$off['role'], $off['status']]);
        self::assertSame([], $this->items('/subscriptions', $dev), 'a deactivated member sees nothing');
        $on = $this->api('PATCH', $path, $owner, ['status' => 'active', 'role' => 'editor']);
        self::assertSame(['editor', 'active'], [$on['role'], $on['status']]);
        self::assertCount(1, $this->items('/subscriptions', $dev));
        self::assertCount(2, $this->items("/subscriptions/{$subscription->getId()}/audit?action=member.updated", $owner));

        $this->api('PATCH', $path, $owner, ['status' => 'bogus']);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', $path, $owner, ['role' => 'owner']);
        self::assertSame(422, $this->statusCode());
    }

    public function testStrangersAndMembersCannotReadOrChangeThem(): void
    {
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $stranger = $this->user('stranger@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->customer('Other', $stranger);
        $subscription = $this->subscription($customer, 'demo');
        $this->member($dev, $subscription, Role::Developer);
        $path = "/subscriptions/{$subscription->getId()}/members/{$dev->getId()}";

        $this->api('GET', $path, $stranger);
        self::assertSame(404, $this->statusCode());
        $this->api('PATCH', $path, $stranger, ['status' => 'disabled']);
        self::assertSame(404, $this->statusCode());
        $this->api('PATCH', $path, $dev, ['status' => 'disabled']);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', "/subscriptions/{$subscription->getId()}/members/{$owner->getId()}", $owner);
        self::assertSame(404, $this->statusCode(), 'an owner has implicit access and is no member of the subscription');
    }
}
