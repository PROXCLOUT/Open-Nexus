<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Database administration in the browser (phpMyAdmin/Adminer): sessions with the hash of their token. */
final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'database_admin_sessions';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('database_admin_sessions');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('ended_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('tool', 'string', ['length' => 16]);
        $t->addColumn('token_hash', 'string', ['length' => 64]);
        $t->addColumn('read_only', 'boolean');
        $t->addColumn('idle_minutes', 'integer');
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('service_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['token_hash'], 'UNIQ_DBADMIN_TOKEN_HASH');
        $t->addIndex(['service_id'], 'IDX_DBADMIN_SERVICE');
        $t->addForeignKeyConstraint('services', ['service_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('database_admin_sessions');
    }
}
