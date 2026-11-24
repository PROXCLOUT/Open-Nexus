<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** WordPress toolkit (Q17): `wordpress_installs` (installations found in services, state of the last scan). */
final class Version20261215170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'wordpress_installs';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('wordpress_installs');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('data', 'json');
        $t->addColumn('version', 'string', ['length' => 40]);
        $t->addColumn('update_version', 'string', ['length' => 40, 'notnull' => false]);
        $t->addColumn('site_url', 'string', ['length' => 500]);
        $t->addColumn('multisite', 'boolean');
        $t->addColumn('locale', 'string', ['length' => 20]);
        $t->addColumn('maintenance', 'boolean');
        $t->addColumn('maintenance_ends_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('scanned_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('pending_hardening', 'boolean');
        $t->addColumn('staging_environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->addColumn('service_id', 'string', ['length' => 26]);
        $t->addColumn('path', 'string', ['length' => 255]);
        $t->addColumn('from_store_template', 'boolean');
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['service_id', 'path']);
        $t->addIndex(['environment_id']);
        $t->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('wordpress_installs');
    }
}
