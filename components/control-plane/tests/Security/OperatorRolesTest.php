<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\Membership;
use App\Entity\User;
use App\Security\OperatorRoles;
use App\Security\Role;
use App\Tests\ApiTestCase;

/** Operator roles (ADR-0021): administrators reach customer content without a grant (recorded and visible), other roles keep the grant model, no escalation, last administrator protected. */
final class OperatorRolesTest extends ApiTestCase
{
    private User $owner;
    private User $admin;
    private Customer $customer;
    private Environment $environment;
    private string $serviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->admin = $this->user('admin@example.test', operator: true);
        $this->customer = $this->customer('Rollen GmbH', $this->owner);
        $this->environment = $this->environment($this->customer, 'shop');
        $this->serviceId = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']])['resource']['id'];
    }

    private function subscriptionId(): string
    {
        return (string) $this->environment->subscriptionId();
    }

    private function operatorWith(string $email, string $roleId): User
    {
        $user = $this->user($email, operator: true);
        $this->api('PUT', "/system/operators/{$user->getId()}/role", $this->admin, ['roleId' => $roleId]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));

        return $user;
    }

    public function testMigrationDefaultAndNewOperatorsAreAdministrators(): void
    {
        $membership = $this->em->getRepository(Membership::class)->findOneBy(['user' => $this->admin, 'role' => Role::Operator]);
        self::assertSame('administrator', $membership->getOperatorRole());
        self::assertNull($membership->getCustomRole());
        $migration = (string) file_get_contents(dirname(__DIR__, 2).'/migrations/Version20261217000000.php');
        self::assertStringContainsString("SET operator_role = 'administrator'", $migration);
        $me = $this->api('GET', '/me', $this->admin);
        self::assertSame('administrator', $me['operatorRole']['id']);
        self::assertContains('content.access', $me['capabilities']);
        self::assertContains('operator.team.manage', $me['capabilities']);
    }

    public function testAdministratorPassesWithoutGrantButEveryAccessIsRecordedAndVisibleToTheCustomer(): void
    {
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->admin);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $this->api('GET', "/services/{$this->serviceId}/env", $this->admin);
        self::assertSame(200, $this->statusCode());

        $seen = $this->items("/subscriptions/{$this->subscriptionId()}/audit?action=operator.content_access", $this->owner);
        self::assertCount(2, $seen, 'the customer sees every access of the operator');
        $operations = array_column(array_column($seen, 'metadata'), 'operation');
        sort($operations);
        self::assertSame(['getServiceLogs', 'listServiceEnv'], $operations);
        self::assertEqualsCanonicalizing(['logs', 'env'], array_column(array_column($seen, 'metadata'), 'content_type'));
        self::assertSame('environment', $seen[0]['metadata']['scope']['type']);
        self::assertSame('support', $seen[0]['actor']['type']);
        self::assertSame($this->admin->getId(), $this->items('/system/audit?action=operator.content_access', $this->admin)[0]['actor']['id']);
        self::assertNotEmpty($this->items('/system/audit?action=operator.content_access', $this->admin));
        self::assertContains('operator.content_access', array_column($this->items('/notifications', $this->owner), 'key'));
    }

    public function testTheCustomerNotificationCanBeSwitchedOffButTheAuditStays(): void
    {
        $version = $this->api('GET', '/system/settings/security', $this->admin)['version'];
        $this->api('PATCH', '/system/settings/security', $this->admin, ['version' => $version, 'changes' => ['notifyCustomerOnOperatorAccess' => false]]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->admin);
        self::assertSame(200, $this->statusCode());
        self::assertNotContains('operator.content_access', array_column($this->items('/notifications', $this->owner), 'key'));
        self::assertCount(1, $this->items("/subscriptions/{$this->subscriptionId()}/audit?action=operator.content_access", $this->owner));
    }

    public function testSupportRoleStillNeedsAGrant(): void
    {
        $support = $this->operatorWith('support@example.test', 'support');
        $this->api('GET', "/services/{$this->serviceId}/logs", $support);
        $this->assertProblem(403, 'support.access_required');
        $this->api('GET', '/system/nodes', $support);
        self::assertSame(200, $this->statusCode(), 'everything else works as before');
        $this->api('GET', '/system/operators', $support);
        self::assertSame(200, $this->statusCode(), 'may read the team');
        $this->api('PATCH', '/system/operator-roles/readonly', $support, ['capabilities' => ['customer.read']]);
        $this->assertProblem(403, 'auth.forbidden');
        self::assertSame([], $this->items("/subscriptions/{$this->subscriptionId()}/audit?action=operator.content_access", $this->owner));
    }

    /** Custom roles of earlier versions keep working for their members (frozen legacy data) */
    public function testALegacyCustomRoleStillLimitsAndGrantsContentAccessButIsFrozen(): void
    {
        $viewer = $this->legacyOperator('logs@example.test', ['service.read', 'service.logs', 'content.access'], 'Logs');
        $roleId = $viewer->getMemberships()[0]->getCustomRole()->getId();
        $this->api('GET', "/services/{$this->serviceId}/logs", $viewer);
        self::assertSame(200, $this->statusCode(), 'content.access passes without a grant');
        $this->api('GET', "/services/{$this->serviceId}/env", $viewer);
        $this->assertProblem(403, 'auth.forbidden'); // service.env.read is not part of the role
        $this->api('GET', '/system/nodes', $viewer);
        $this->assertProblem(403, 'auth.forbidden');

        $roles = array_column($this->api('GET', '/system/operator-roles', $this->admin)['items'], null, 'id');
        self::assertSame([false, true, 1], [$roles[$roleId]['builtin'], $roles[$roleId]['legacy'], $roles[$roleId]['operatorCount']]);

        // frozen: not editable, not assignable to anybody else, no way to create or delete roles
        $this->api('PATCH', "/system/operator-roles/{$roleId}", $this->admin, ['capabilities' => ['service.read']]);
        $this->assertProblem(409, 'operator.role_legacy');
        $other = $this->operatorWith('other@example.test', 'readonly');
        $this->api('PUT', "/system/operators/{$other->getId()}/role", $this->admin, ['roleId' => $roleId]);
        $this->assertProblem(409, 'operator.role_legacy');
        $this->api('POST', '/system/operator-roles', $this->admin, ['capabilities' => ['customer.read']]);
        self::assertSame(405, $this->statusCode(), 'roles cannot be created');
        $this->api('DELETE', "/system/operator-roles/{$roleId}", $this->admin);
        self::assertSame(405, $this->statusCode(), 'roles cannot be deleted');

        // moving the last member to a fixed role makes the legacy role disappear from the list (the row stays)
        $this->api('PUT', "/system/operators/{$viewer->getId()}/role", $this->admin, ['roleId' => 'readonly']);
        self::assertSame(200, $this->statusCode());
        self::assertArrayNotHasKey($roleId, array_column($this->api('GET', '/system/operator-roles', $this->admin)['items'], null, 'id'));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM operator_roles WHERE id = ?', [$roleId]));
        $this->api('PATCH', '/system/operator-roles/administrator', $this->admin, ['capabilities' => []]);
        $this->assertProblem(409, 'operator.role_builtin');
    }

    /** The permissions of a fixed role are adjustable by an administrator, with the guard rails of the role model */
    public function testThePermissionsOfAFixedRoleAreAdjustable(): void
    {
        $tech = $this->operatorWith('tech@example.test', 'technician');
        $this->api('GET', "/services/{$this->serviceId}", $tech);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', '/system/operator-roles', $this->admin);
        $role = array_column($this->api('GET', '/system/operator-roles', $this->admin)['items'], null, 'id')['technician'];
        self::assertSame([true, true, false], [$role['builtin'], $role['adjustable'], $role['legacy']]);
        self::assertSame($role['capabilities'], $role['defaultCapabilities']);

        $fewer = array_values(array_diff($role['capabilities'], ['service.control']));
        $updated = $this->api('PATCH', '/system/operator-roles/technician', $this->admin, ['capabilities' => $fewer]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertNotContains('service.control', $updated['capabilities']);
        self::assertContains('service.control', $updated['defaultCapabilities'], 'the shipped state stays visible for a reset');
        $this->api('POST', "/services/{$this->serviceId}/stop", $tech);
        $this->assertProblem(403, 'auth.forbidden');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_events WHERE action = 'operator.role.updated'"));

        // never the administrator-only capabilities, never unknown ones, never the administrator role
        $this->api('PATCH', '/system/operator-roles/technician', $this->admin, ['capabilities' => ['customer.read', 'content.access']]);
        $this->assertProblem(422, 'operator.role_admin_only');
        $this->api('PATCH', '/system/operator-roles/technician', $this->admin, ['capabilities' => ['does.not.exist']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('PATCH', '/system/operator-roles/administrator', $this->admin, ['capabilities' => ['customer.read']]);
        $this->assertProblem(409, 'operator.role_builtin');

        // administrators only, and never more than the editor holds
        $this->api('PATCH', '/system/operator-roles/readonly', $tech, ['capabilities' => ['customer.read']]);
        $this->assertProblem(403, 'auth.forbidden');
        $limited = $this->legacyOperator('limited@example.test', ['operator.team.read', 'operator.team.manage', 'customer.read']);
        $this->api('PATCH', '/system/operator-roles/readonly', $limited, ['capabilities' => ['customer.read']]);
        $this->assertProblem(403, 'auth.forbidden', 'a legacy role is not an administrator');

        // other roles are not affected, and the adjusted role can be put back to the shipped permissions
        self::assertContains('service.control', OperatorRoles::defaultCapabilities('technician'));
        $this->api('PATCH', '/system/operator-roles/technician', $this->admin, ['capabilities' => $role['defaultCapabilities']]);
        $this->api('POST', "/services/{$this->serviceId}/stop", $tech);
        self::assertNotSame(403, $this->statusCode());
    }

    public function testRolesValidateTheCatalogAndNeverGrantMoreThanTheEditorHolds(): void
    {
        // an editor can never hand out what he does not hold himself (guard of the controller, reached by a restricted operator)
        $limited = $this->legacyOperator('limited@example.test', ['customer.read']);
        $controller = static::getContainer()->get(\App\Team\OperatorTeamController::class);
        $guard = new \ReflectionMethod($controller, 'assertHeld');
        $limited = $this->em->find(User::class, $limited->getId());
        $guard->invoke($controller, $limited, ['customer.read']);
        try {
            $guard->invoke($controller, $limited, ['customer.read', 'billing.manage', 'content.access']);
            self::fail('escalation must be refused');
        } catch (\App\Api\ProblemException $e) {
            self::assertSame('operator.role_escalation', $e->errorCode);
        }

        $catalog = $this->api('GET', '/system/operator-capabilities', $this->admin)['items'];
        $content = array_values(array_filter($catalog, static fn (array $c) => $c['id'] === 'content.access'))[0];
        self::assertTrue($content['sensitive']);
        self::assertSame(['content', 'access'], [$content['area'], $content['action']]);
        self::assertEqualsCanonicalizing(OperatorRoles::catalog(), array_column($catalog, 'id'));
    }

    public function testNonAdministratorsCannotEditRolesEvenWithTheCapabilityInALegacyRole(): void
    {
        $manager = $this->legacyOperator('manager@example.test', ['operator.team.read', 'operator.team.manage', 'customer.read'], 'Verwalter');
        $this->api('PATCH', '/system/operator-roles/readonly', $manager, ['capabilities' => ['customer.read']]);
        $this->assertProblem(403, 'auth.forbidden');
        $this->api('PUT', "/system/operators/{$manager->getId()}/role", $manager, ['roleId' => 'administrator']);
        $this->assertProblem(403, 'auth.forbidden');
    }

    public function testTheLastAdministratorCannotBeDemotedAndNoOneCanSelfPromote(): void
    {
        $this->api('PUT', "/system/operators/{$this->admin->getId()}/role", $this->admin, ['roleId' => 'support']);
        $this->assertProblem(409, 'operator.last_administrator');
        // a second administrator makes the demotion possible
        $second = $this->operatorWith('second@example.test', 'administrator');
        $this->api('PUT', "/system/operators/{$this->admin->getId()}/role", $second, ['roleId' => 'technician']);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        // the former administrator is now restricted: no longer able to promote himself
        $this->api('PUT', "/system/operators/{$this->admin->getId()}/role", $this->admin, ['roleId' => 'administrator']);
        $this->assertProblem(403, 'auth.forbidden');
        $this->api('PUT', "/system/operators/{$second->getId()}/role", $second, ['roleId' => 'readonly']);
        $this->assertProblem(409, 'operator.last_administrator');
        self::assertNotEmpty($this->items('/system/audit?action=operator.role.assigned', $second));
        $this->api('GET', "/services/{$this->serviceId}/logs", $this->admin);
        $this->assertProblem(403, 'support.access_required');
    }

    public function testBuiltinPresets(): void
    {
        $admin = OperatorRoles::builtinCapabilities('administrator');
        self::assertNull($admin, 'null = everything');
        $support = OperatorRoles::builtinCapabilities('support');
        self::assertNotContains('content.access', $support);
        self::assertNotContains('operator.team.manage', $support);
        self::assertContains('files.write', $support);
        $technician = OperatorRoles::builtinCapabilities('technician');
        self::assertContains('service.control', $technician);
        self::assertNotContains('billing.manage', $technician);
        $readonly = OperatorRoles::builtinCapabilities('readonly');
        self::assertContains('system.read', $readonly);
        self::assertNotContains('service.control', $readonly);
        self::assertNotContains('content.access', $readonly);
    }
}
