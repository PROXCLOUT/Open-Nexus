<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\OperatorRoles;
use App\Tests\ApiTestCase;

require_once dirname(__DIR__, 2).'/migrations/Version20261231000500.php';

/** Fixed roles (HP-10): operators of a custom role move to the nearest fixed role with equal or fewer permissions; nobody gains anything, nothing is deleted. */
final class OperatorRolesMigrationTest extends ApiTestCase
{
    private function migrate(): void
    {
        $c = $this->em->getConnection();
        $migration = new \DoctrineMigrations\Version20261231000500($c, new \Psr\Log\NullLogger());
        $migration->postUp(new \Doctrine\DBAL\Schema\Schema());
        $this->em->clear();
    }

    private function roleOf(string $email): array
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT m.operator_role, m.custom_role_id FROM memberships m JOIN users u ON u.id = m.user_id WHERE u.email = ?', [$email]);

        return [$row['operator_role'], $row['custom_role_id'] !== null];
    }

    public function testMembersMoveToTheLargestFixedRoleThatLosesNothingAndGainsNothing(): void
    {
        $this->user('admin@example.test', operator: true);
        $support = OperatorRoles::defaultCapabilities('support');
        $readonly = OperatorRoles::defaultCapabilities('readonly');

        // everything of support plus content.access: moves to support, content.access is dropped (never more than before)
        $this->legacyOperator('a@example.test', [...$support, 'content.access']);
        // exactly the read capabilities: readonly
        $this->legacyOperator('b@example.test', $readonly);
        // administrator-like role: never administrator, support at most
        $this->legacyOperator('c@example.test', OperatorRoles::catalog());
        // fewer than every fixed role: stays on its (now frozen) custom role
        $this->legacyOperator('d@example.test', ['customer.read']);
        $this->legacyOperator('e@example.test', ['service.read'], 'Extra');

        $before = $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM operator_roles');
        $this->migrate();

        self::assertSame(['support', false], $this->roleOf('a@example.test'));
        self::assertSame(['readonly', false], $this->roleOf('b@example.test'));
        self::assertSame(['support', false], $this->roleOf('c@example.test'));
        self::assertSame(['custom', true], $this->roleOf('d@example.test'), 'no fixed role with equal or fewer permissions: kept as legacy');
        self::assertSame(['custom', true], $this->roleOf('e@example.test'));
        self::assertSame(['administrator', false], $this->roleOf('admin@example.test'), 'built-in roles are untouched');
        self::assertSame($before, $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM operator_roles'), 'nothing is deleted');

        $this->migrate();
        self::assertSame(['support', false], $this->roleOf('a@example.test'), 'running it twice changes nothing');
    }
}
