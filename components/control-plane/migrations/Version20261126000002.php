<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Hosting: files, terminal sessions, SSH users. Written against the Schema API (PostgreSQL and SQLite). */
final class Version20261126000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hosting: files, terminal sessions, SSH users.';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('ssh_users');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('last_login_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('username', 'string', ['length' => 32]);
        $t->addColumn('public_keys', 'json');
        $t->addColumn('shell', 'boolean');
        $t->addColumn('service_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['environment_id', 'username'], 'UNIQ_9AD89799903E3A94F85E0677');
        $t->addIndex(['environment_id'], 'IDX_9AD89799903E3A94');
        $t = $schema->createTable('terminal_sessions');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('closed_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('service_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('max_minutes', 'integer');
        $t->addColumn('idle_minutes', 'integer');
        $t->addColumn('recording', 'boolean');
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['environment_id'], 'IDX_489BD2A4903E3A94');
        $schema->getTable('ssh_users')->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('terminal_sessions')->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('terminal_sessions');
        $schema->dropTable('ssh_users');
    }
}
