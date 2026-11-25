<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Operator roles (ADR-0021): custom roles and the role of each operator. Existing operators become Administrators (nobody loses access). */
final class Version20261217000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'operator_roles; memberships.operator_role, memberships.custom_role_id (existing operators: administrator)';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('operator_roles');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('name', 'string', ['length' => 60]);
        $t->addColumn('description', 'string', ['length' => 300, 'notnull' => false]);
        $t->addColumn('capabilities', 'json');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);

        $m = $schema->getTable('memberships');
        $m->addColumn('operator_role', 'string', ['length' => 20, 'default' => 'administrator']);
        $m->addColumn('custom_role_id', 'string', ['length' => 26, 'notnull' => false]);
        $m->addForeignKeyConstraint('operator_roles', ['custom_role_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $m->addIndex(['custom_role_id']);
    }

    public function postUp(Schema $schema): void
    {
        // explicit, even though the column default is the same: the first administrator keeps full access
        $this->connection->executeStatement("UPDATE memberships SET operator_role = 'administrator', custom_role_id = NULL WHERE role = 'operator'");
    }
}
