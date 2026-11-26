<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ADR-0025 phase 2: DNS templates with versions and their assignment to zones and subdomains. */
final class Version20261226000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'dns_templates, dns_template_versions, dns_template_assignments';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('dns_templates');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('kind', 'string', ['length' => 12]);
        $t->addColumn('scope', 'string', ['length' => 10]);
        $t->addColumn('records', 'json');
        $t->addColumn('description', 'text', ['notnull' => false]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('plan_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('is_default', 'boolean');
        $t->addColumn('builtin', 'boolean');
        $t->addColumn('version', 'integer');
        $t->addColumn('archived', 'boolean');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);

        $v = $schema->createTable('dns_template_versions');
        $v->addColumn('id', 'string', ['length' => 26]);
        $v->addColumn('template_id', 'string', ['length' => 26]);
        $v->addColumn('version', 'integer');
        $v->addColumn('records', 'json');
        $v->addColumn('created_by', 'string', ['length' => 190, 'notnull' => false]);
        $v->addColumn('created_at', 'datetime_immutable');
        $v->setPrimaryKey(['id']);
        $v->addUniqueIndex(['template_id', 'version']);

        $a = $schema->createTable('dns_template_assignments');
        $a->addColumn('id', 'string', ['length' => 26]);
        $a->addColumn('zone_id', 'string', ['length' => 26]);
        $a->addColumn('template_id', 'string', ['length' => 26]);
        $a->addColumn('host', 'string', ['length' => 253]);
        $a->addColumn('mode', 'string', ['length' => 10]);
        $a->addColumn('pinned_version', 'integer', ['notnull' => false]);
        $a->addColumn('created_at', 'datetime_immutable');
        $a->setPrimaryKey(['id']);
        $a->addUniqueIndex(['zone_id', 'host', 'template_id']);
        $a->addForeignKeyConstraint('dns_zones', ['zone_id'], ['id'], ['onDelete' => 'CASCADE']);
        $a->addForeignKeyConstraint('dns_templates', ['template_id'], ['id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('dns_template_assignments');
        $schema->dropTable('dns_template_versions');
        $schema->dropTable('dns_templates');
    }
}
