<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Tests\ApiTestCase;

/** ADR-0021 addendum: places that asked only `isOperator()` now ask the precise capability; per role (Administrator, Support, Techniker, Nur lesen, custom). */
final class OperatorCapabilityChecksTest extends ApiTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('admin@example.test', operator: true);
    }

    private function role(string $email, string $builtin): User
    {
        return $this->user($email, operator: true, operatorRole: $builtin);
    }

    private function custom(string $email, array $capabilities): User
    {
        $role = $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'R '.$email, 'capabilities' => $capabilities]);
        self::assertSame(201, $this->statusCode(), json_encode($this->lastProblem()));
        $user = $this->user($email, operator: true);
        $this->api('PUT', "/system/operators/{$user->getId()}/role", $this->admin, ['roleId' => $role['id']]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));

        return $user;
    }

    public function testCustomerNotesNeedTheNotesCapability(): void
    {
        $customer = $this->customer('Notiz GmbH', $this->user('owner@example.test'));
        $path = '/customers/'.$customer->getId();
        foreach (['admin' => $this->admin, 'support' => $this->role('support@example.test', 'support')] as $name => $user) {
            $this->api('PATCH', $path, $user, ['notes' => "von {$name}"]);
            self::assertSame(200, $this->statusCode(), $name);
        }
        $this->api('PATCH', $path, $this->role('tech@example.test', 'technician'), ['notes' => 'x']);
        $this->assertProblem(403, 'auth.forbidden');
        self::assertSame('customer.notes.manage', $this->lastProblem()['params']['capability']);
        $this->api('PATCH', $path, $this->role('ro@example.test', 'readonly'), ['notes' => 'x']);
        self::assertSame(403, $this->statusCode());
        $custom = $this->custom('custom@example.test', ['customer.read', 'customer.update']);
        $this->api('PATCH', $path, $custom, ['notes' => 'x']);
        self::assertSame(403, $this->statusCode());
        $this->api('PATCH', $path, $custom, ['name' => 'Notiz AG']); // the rest of the customer stays editable
        self::assertSame(200, $this->statusCode());
        $withNotes = $this->custom('notes@example.test', ['customer.read', 'customer.update', 'customer.notes.manage']);
        $this->api('PATCH', $path, $withNotes, ['notes' => 'ok']);
        self::assertSame(200, $this->statusCode());
    }

    public function testNonSelfServicePlanNeedsServicePlanManage(): void
    {
        $customer = $this->customer('Plan GmbH', $this->user('owner@example.test'));
        $internal = $this->plan('Intern');
        $body = ['customerId' => $customer->getId(), 'planId' => $internal->getId()];
        $this->api('POST', '/subscriptions', $this->role('tech@example.test', 'technician'), $body + ['name' => 'T-Abo']);
        $this->assertProblem(404, 'serviceplan.not_found');
        $this->api('POST', '/subscriptions', $this->role('support@example.test', 'support'), $body + ['name' => 'S-Abo']);
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        $this->api('POST', '/subscriptions', $this->admin, $body + ['name' => 'A-Abo']);
        self::assertSame(202, $this->statusCode());
        // a self-service plan stays available to a technician
        $this->api('POST', '/subscriptions', $this->role('tech2@example.test', 'technician'), ['customerId' => $customer->getId(), 'planId' => $this->plan('Offen', true)->getId(), 'name' => 'T2']);
        self::assertSame(202, $this->statusCode());
    }

    public function testCustomerSearchNeedsCustomerRead(): void
    {
        $this->customer('Suchfirma GmbH', $this->user('owner@example.test'));
        $types = static fn (array $items): array => array_column($items, 'type');
        self::assertContains('customer', $types($this->items('/search?q=Suchfirma', $this->role('ro@example.test', 'readonly'))));
        $custom = $this->custom('custom@example.test', ['system.read', 'subscription.read']);
        self::assertNotContains('customer', $types($this->items('/search?q=Suchfirma', $custom)));
    }

    public function testOperatorCanIsFalseForCustomersAndRolesWithoutTheCapability(): void
    {
        $owner = $this->user('owner@example.test');
        $this->customer('X GmbH', $owner);
        $ro = $this->role('ro@example.test', 'readonly');
        $owner = $this->em->find(User::class, $owner->getId());
        self::assertFalse($owner->operatorCan('store.read'));
        self::assertTrue($this->em->find(User::class, $this->admin->getId())->operatorCan('store.manage'));
        $ro = $this->em->find(User::class, $ro->getId());
        self::assertTrue($ro->operatorCan('store.read'));
        self::assertFalse($ro->operatorCan('store.manage'));
    }
}
