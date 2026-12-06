<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Security\OperatorRoles;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fixed operator roles (HP-10): custom roles are no longer created. Operators on a custom role move to the LARGEST fixed role
 * (`support`, then `technician`, then `readonly`) whose shipped permissions are all contained in the custom role, so nobody gains anything
 * (a permission of the custom role that the fixed role lacks is dropped, e.g. `content.access`). Never `administrator`.
 * If no fixed role fits, the operator stays on the custom role, which is kept as a frozen legacy role (not editable, not assignable again).
 * Nothing is deleted: the `operator_roles` rows stay. Operators of the built-in roles are not touched.
 */
final class Version20270101000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'fixed operator roles: move members of custom roles to the nearest fixed role with equal or fewer permissions';
    }

    public function up(Schema $schema): void
    {
        // data-dependent: done in postUp
    }

    public function postUp(Schema $schema): void
    {
        $catalog = OperatorRoles::catalog();
        $roles = $this->connection->fetchAllAssociative('SELECT id, name, capabilities FROM operator_roles');
        foreach ($roles as $role) {
            $held = array_values(array_intersect(json_decode((string) $role['capabilities'], true) ?: [], $catalog));
            $target = null;
            foreach (OperatorRoles::ADJUSTABLE as $fixed) {
                $caps = OperatorRoles::defaultCapabilities($fixed) ?? [];
                if (array_diff($caps, $held) === []) {
                    $target = $fixed;
                    break;
                }
            }
            if ($target === null) {
                $this->write(sprintf('operator role "%s" kept as frozen legacy role (no fixed role with equal or fewer permissions)', $role['name']));
                continue;
            }
            $moved = $this->connection->executeStatement(
                "UPDATE memberships SET operator_role = ?, custom_role_id = NULL WHERE operator_role = 'custom' AND custom_role_id = ?",
                [$target, $role['id']],
            );
            $moved > 0 && $this->write(sprintf('%d operator(s) of custom role "%s" moved to the fixed role "%s"', $moved, $role['name'], $target));
        }
    }

    public function down(Schema $schema): void
    {
        // a move to a fixed role is not reversible (the old assignment is not kept); the custom role rows are untouched
    }
}
