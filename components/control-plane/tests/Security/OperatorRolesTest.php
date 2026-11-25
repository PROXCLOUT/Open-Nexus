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
        $this->api('POST', '/system/operator-roles', $support, ['name' => 'Neu', 'capabilities' => ['customer.read']]);
        $this->assertProblem(403, 'auth.forbidden');
        self::assertSame([], $this->items("/subscriptions/{$this->subscriptionId()}/audit?action=operator.content_access", $this->owner));
    }

    public function testCustomRoleLimitsAndContentAccessThroughTheRole(): void
    {
        $role = $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Logs', 'description' => 'Nur Dienste lesen', 'capabilities' => ['service.read', 'service.logs', 'content.access']]);
        self::assertSame(201, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertTrue($role['grantsContentAccess']);
        $viewer = $this->operatorWith('logs@example.test', $role['id']);
        $this->api('GET', "/services/{$this->serviceId}/logs", $viewer);
        self::assertSame(200, $this->statusCode(), 'content.access passes without a grant');
        $this->api('GET', "/services/{$this->serviceId}/env", $viewer);
        $this->assertProblem(403, 'auth.forbidden'); // service.env.read is not part of the role
        $this->api('GET', '/system/nodes', $viewer);
        $this->assertProblem(403, 'auth.forbidden');

        // without content.access the role falls back to the grant model
        $this->api('PATCH', "/system/operator-roles/{$role['id']}", $this->admin, ['name' => 'Logs', 'capabilities' => ['service.read', 'service.logs']]);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', "/services/{$this->serviceId}/logs", $viewer);
        $this->assertProblem(403, 'support.access_required');

        $roles = array_column($this->api('GET', '/system/operator-roles', $this->admin)['items'], null, 'id');
        self::assertSame(1, $roles[$role['id']]['operatorCount']);
        $this->api('DELETE', "/system/operator-roles/{$role['id']}", $this->admin);
        $this->assertProblem(409, 'operator.role_in_use');
        $this->api('PUT', "/system/operators/{$viewer->getId()}/role", $this->admin, ['roleId' => 'readonly']);
        $this->api('DELETE', "/system/operator-roles/{$role['id']}", $this->admin);
        self::assertSame(204, $this->statusCode());
        $this->api('PATCH', '/system/operator-roles/administrator', $this->admin, ['name' => 'x', 'capabilities' => []]);
        $this->assertProblem(409, 'operator.role_builtin');
    }

    public function testRolesValidateTheCatalogAndNeverGrantMoreThanTheEditorHolds(): void
    {
        $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Kaputt', 'capabilities' => ['does.not.exist']]);
        $this->assertProblem(422, 'validation.failed');
        $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Kunden', 'capabilities' => ['customer.read']]);
        self::assertSame(201, $this->statusCode());

        // an editor can never hand out what he does not hold himself (guard of the controller, reached by a restricted operator)
        $limited = $this->operatorWith('limited@example.test', $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Eng', 'capabilities' => ['customer.read']])['id']);
        $controller = new \App\Team\OperatorTeamController($this->em, static::getContainer()->get(\App\Audit\Audit::class));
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

    public function testNonAdministratorsCannotEditRolesEvenWithTheCapabilityInACustomRole(): void
    {
        $role = $this->api('POST', '/system/operator-roles', $this->admin, ['name' => 'Verwalter', 'capabilities' => ['operator.team.read', 'operator.team.manage', 'customer.read']]);
        $manager = $this->operatorWith('manager@example.test', $role['id']);
        $this->api('POST', '/system/operator-roles', $manager, ['name' => 'Neu', 'capabilities' => ['customer.read']]);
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
