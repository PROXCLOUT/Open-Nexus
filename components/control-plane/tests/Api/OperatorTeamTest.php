<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\User;
use App\Tests\ApiTestCase;

/** The operator team list: person detail with sign-in state, deactivate / reactivate, remove, and the protection of the last administrator and of oneself. */
final class OperatorTeamTest extends ApiTestCase
{
    public function testDetailShowsRoleStatusAndSignInState(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        $this->authenticator($tech);
        $this->login($tech);

        $detail = $this->api('GET', "/system/operators/{$tech->getId()}", $admin);
        self::assertSame(200, $this->statusCode());
        self::assertSame(['technician', 'active', 1, false], [$detail['role']['id'], $detail['status'], $detail['security']['passkeys'], $detail['security']['totp']]);
        self::assertNotNull($detail['security']['lastLoginAt']);
        $idle = $this->user('idle@example.test', operator: true);
        self::assertNull($this->api('GET', "/system/operators/{$idle->getId()}", $admin)['security']['lastLoginAt']);
    }

    public function testDeactivateAndReactivateTakesTheAccessAndIsAudited(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        $path = "/system/operators/{$tech->getId()}";

        $this->api('GET', '/system/operators', $tech);
        self::assertSame(200, $this->statusCode());
        $off = $this->api('PATCH', $path, $admin, ['status' => 'disabled']);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertSame(['technician', 'disabled'], [$off['role']['id'], $off['status']]);
        $this->api('GET', '/system/operators', $tech);
        self::assertSame(403, $this->statusCode(), 'a deactivated operator has no operator access');
        $on = $this->api('PATCH', $path, $admin, ['status' => 'active']);
        self::assertSame('active', $on['status']);
        $this->api('GET', '/system/operators', $tech);
        self::assertSame(200, $this->statusCode());
        self::assertCount(2, $this->items('/system/audit?action=operator.status.changed', $admin));
        $this->api('PATCH', $path, $admin, ['status' => 'bogus']);
        self::assertSame(422, $this->statusCode());
    }

    public function testNobodyDeactivatesOrRemovesThemselvesSoTheLastAdministratorStays(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $path = "/system/operators/{$admin->getId()}";

        $this->api('PATCH', $path, $admin, ['status' => 'disabled']);
        $this->assertProblem(409, 'operator.self');
        $this->api('DELETE', $path, $admin);
        $this->assertProblem(409, 'operator.self');
        $this->api('PUT', "{$path}/role", $admin, ['roleId' => 'support']);
        $this->assertProblem(409, 'operator.last_administrator');

        // a second administrator: the first can go, the remaining one is again the last and stays
        $second = $this->user('second@example.test', operator: true);
        $this->api('DELETE', $path, $second);
        self::assertSame(204, $this->statusCode());
        $this->api('DELETE', "/system/operators/{$second->getId()}", $second);
        $this->assertProblem(409, 'operator.self');
        $this->api('PUT', "/system/operators/{$second->getId()}/role", $second, ['roleId' => 'readonly']);
        $this->assertProblem(409, 'operator.last_administrator');
        $this->api('GET', '/system/operators', $second);
        self::assertSame(200, $this->statusCode());
        self::assertCount(1, $this->items('/system/operators', $second));
    }

    public function testRemoveKeepsTheAccountButEndsTheOperatorAccess(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'readonly');
        $this->api('DELETE', "/system/operators/{$tech->getId()}", $admin);
        self::assertSame(204, $this->statusCode());
        $this->api('GET', '/system/operators', $tech);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', "/system/operators/{$tech->getId()}", $admin);
        $this->assertProblem(404, 'operator.not_found');
        self::assertCount(1, $this->items('/system/audit?action=operator.removed', $admin));
        self::assertNotNull($this->em->find(User::class, $tech->getId()), 'the account stays');
    }

    public function testOnlyAdministratorsManageAndCustomerUsersAreNoOperators(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        $owner = $this->user('owner@example.test');
        $this->customer('Demo', $owner);

        $this->api('PATCH', "/system/operators/{$admin->getId()}", $tech, ['status' => 'disabled']);
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', "/system/operators/{$admin->getId()}", $tech);
        self::assertSame(403, $this->statusCode());
        $this->api('GET', "/system/operators/{$admin->getId()}", $owner);
        self::assertSame(403, $this->statusCode(), 'customers have no operator access');
        $this->api('GET', "/system/operators/{$owner->getId()}", $admin);
        $this->assertProblem(404, 'operator.not_found');
        $this->api('PATCH', "/system/operators/{$owner->getId()}", $admin, ['status' => 'disabled']);
        $this->assertProblem(404, 'operator.not_found');
        $this->api('DELETE', "/system/operators/{$owner->getId()}", $admin);
        $this->assertProblem(404, 'operator.not_found');
    }
}
