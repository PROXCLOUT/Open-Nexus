<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Links to set a password (invitation, reset): single use, time limited, only the hash of the token is stored. */
final class Version20261230000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'password_links';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('password_links');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('purpose', 'string', ['length' => 10]);
        $t->addColumn('token_hash', 'string', ['length' => 64]);
        $t->addColumn('created_by', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('revoked_at', 'datetime_immutable', ['notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['token_hash']);
        $t->addIndex(['user_id']);
        $t->addForeignKeyConstraint('users', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('password_links');
    }
}
