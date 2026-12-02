<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Membership;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** The people list of a customer: detail with sign-in state, edit name and role, deactivate and reactivate. */
final class CustomerPeopleTest extends ApiTestCase
{
    public function testDetailShowsRoleStatusAndSignInState(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $admin = $this->user('admin@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->em->persist(new Membership($this->managed($admin), Role::Admin, $this->managed($customer)));
        $this->em->flush();
        $this->authenticator($admin);
        $this->login($admin);

        $detail = $this->api('GET', "/customers/{$customer->getId()}/users/{$admin->getId()}", $operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['admin', 'active', 1, false], [$detail['role'], $detail['status'], $detail['security']['passkeys'], $detail['security']['totp']]);
        self::assertNotNull($detail['security']['lastLoginAt']);
        $fresh = $this->api('GET', "/customers/{$customer->getId()}/users/{$owner->getId()}", $operator);
        self::assertNull($fresh['security']['lastLoginAt']);
    }

    public function testDeactivateAndReactivateKeepsTheRoleButTakesTheAccess(): void
    {
        $owner = $this->user('owner@example.test');
        $admin = $this->user('admin@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->em->persist(new Membership($this->managed($admin), Role::Admin, $this->managed($customer)));
        $this->em->flush();
        $this->subscription($customer, 'demo');
        $path = "/customers/{$customer->getId()}/users/{$admin->getId()}";

        self::assertCount(1, $this->items('/subscriptions', $admin));
        $off = $this->api('PATCH', $path, $owner, ['status' => 'disabled']);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['admin', 'disabled'], [$off['role'], $off['status']]);
        self::assertSame([], $this->items('/subscriptions', $admin), 'a deactivated person sees nothing of the customer');
        $on = $this->api('PATCH', $path, $owner, ['status' => 'active']);
        self::assertSame('active', $on['status']);
        self::assertCount(1, $this->items('/subscriptions', $admin));
    }

    public function testRoleNameAndTheLastOwner(): void
    {
        $owner = $this->user('owner@example.test');
        $admin = $this->user('admin@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->em->persist(new Membership($this->managed($admin), Role::Admin, $this->managed($customer)));
        $other = $this->customer('Other', $this->user('x@example.test'));
        $this->em->persist(new Membership($this->managed($admin), Role::Admin, $this->managed($other)));
        $this->em->flush();
        $path = static fn (string $id) => "/customers/{$customer->getId()}/users/{$id}";

        $this->api('PATCH', $path($owner->getId()), $owner, ['status' => 'disabled']);
        $this->assertProblem(409, 'customer.last_owner');
        $this->api('PATCH', $path($owner->getId()), $owner, ['role' => 'admin']);
        $this->assertProblem(409, 'customer.last_owner');
        $this->api('PATCH', $path($admin->getId()), $owner, ['name' => 'Neuer Name']);
        $this->assertProblem(403, 'password_link.shared_user'); // the account also belongs to another customer
        $renamed = $this->api('PATCH', $path($owner->getId()), $owner, ['name' => 'Chefin']);
        self::assertSame('Chefin', $renamed['name']);
        $promoted = $this->api('PATCH', $path($admin->getId()), $owner, ['role' => 'owner']);
        self::assertSame('owner', $promoted['role']);
        $this->api('PATCH', $path($owner->getId()), $owner, ['status' => 'disabled']);
        self::assertSame(200, $this->statusCode(), 'with a second active owner the first can be switched off');
        $this->api('PATCH', $path($admin->getId()), $admin, ['status' => 'bogus']);
        self::assertSame(422, $this->statusCode());
    }

    public function testStrangersAndMembersCannotEditPeople(): void
    {
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $stranger = $this->user('stranger@example.test');
        $customer = $this->customer('Demo', $owner);
        $this->customer('Other', $stranger);
        $this->member($dev, $this->subscription($customer, 'demo'), Role::Developer);
        $path = "/customers/{$customer->getId()}/users/{$owner->getId()}";

        $this->api('GET', $path, $stranger);
        self::assertSame(404, $this->statusCode());
        $this->api('PATCH', $path, $stranger, ['status' => 'disabled']);
        self::assertSame(404, $this->statusCode());
        $this->api('PATCH', $path, $dev, ['name' => 'Hacker']);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', $path, $dev);
        self::assertSame(403, $this->statusCode());
    }

    /** Regression: a deactivated owner used to count as "another owner", so the only active owner could be demoted or removed and the customer was left without access */
    public function testADeactivatedOwnerDoesNotProtectTheLastActiveOwner(): void
    {
        $first = $this->user('first@example.test');
        $second = $this->user('second@example.test');
        $customer = $this->customer('Demo', $first);
        $this->em->persist(new Membership($this->managed($second), Role::Owner, $this->managed($customer)));
        $this->em->flush();
        $operator = $this->user('op@example.test', operator: true);
        $path = static fn (string $id) => "/customers/{$customer->getId()}/users/{$id}";

        $this->api('PATCH', $path($second->getId()), $first, ['status' => 'disabled']);
        self::assertSame(200, $this->statusCode());
        $this->api('PATCH', $path($first->getId()), $operator, ['role' => 'admin']);
        $this->assertProblem(409, 'customer.last_owner');
        $this->api('DELETE', $path($first->getId()), $operator, ['confirm' => true]);
        $this->assertProblem(409, 'customer.last_owner');
        $this->api('PATCH', $path($first->getId()), $operator, ['status' => 'disabled']);
        $this->assertProblem(409, 'customer.last_owner');

        // the deactivated owner may be demoted (he keeps nothing active), and once reactivated he protects the other one again
        $this->api('PATCH', $path($second->getId()), $first, ['role' => 'admin']);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $this->api('PATCH', $path($second->getId()), $first, ['role' => 'owner', 'status' => 'active']);
        self::assertSame(200, $this->statusCode());
        $this->api('PATCH', $path($first->getId()), $second, ['role' => 'admin']);
        self::assertSame(200, $this->statusCode(), 'with a second active owner the first can be demoted');
    }
}
