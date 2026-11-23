<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Hosting: store sources and project packages. Written against the Schema API (PostgreSQL and SQLite). */
final class Version20261126000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hosting: store sources and project packages.';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('store_sources');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('diagnosis', 'json', ['notnull' => false]);
        $t->addColumn('mirror', 'json');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('type', 'string', ['length' => 20]);
        $t->addColumn('url', 'string', ['length' => 2048]);
        $t->addColumn('trust', 'string', ['length' => 20]);
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('credential', 'text', ['notnull' => false]);
        $t->addColumn('signing_key_fingerprint', 'string', ['length' => 200, 'notnull' => false]);
        $t->addColumn('suite', 'string', ['length' => 100, 'notnull' => false]);
        $t->addColumn('snapshot_date', 'string', ['length' => 20, 'notnull' => false]);
        $t->addColumn('allowlist', 'json');
        $t->setPrimaryKey(['id']);
        $t = $schema->createTable('project_packages');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('diagnosis', 'json', ['notnull' => false]);
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('installed_at', 'datetime_immutable');
        $t->addColumn('source', 'string', ['length' => 10]);
        $t->addColumn('name', 'string', ['length' => 214]);
        $t->addColumn('version', 'string', ['length' => 100]);
        $t->addColumn('integrity', 'string', ['length' => 300, 'notnull' => false]);
        $t->addColumn('sha256', 'string', ['length' => 100, 'notnull' => false]);
        $t->addColumn('snapshot', 'string', ['length' => 20, 'notnull' => false]);
        $t->addColumn('allow_scripts', 'boolean');
        $t->addColumn('allow_scripts_reason', 'string', ['length' => 300, 'notnull' => false]);
        $t->addColumn('trust', 'string', ['length' => 20]);
        $t->addColumn('source_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('findings', 'json');
        $t->addColumn('dev', 'boolean');
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->addColumn('service_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['project_id'], 'IDX_A6FB4B7C166D1F9C');
        $t->addIndex(['environment_id'], 'IDX_A6FB4B7C903E3A94');
        $t->addIndex(['service_id'], 'IDX_A6FB4B7CED5CA9E6');
        $schema->getTable('project_packages')->addForeignKeyConstraint('projects', ['project_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('project_packages')->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('project_packages')->addForeignKeyConstraint('services', ['service_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('project_packages');
        $schema->dropTable('store_sources');
    }
}
