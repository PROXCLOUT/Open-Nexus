<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Hosting: certificates. Written against the Schema API (PostgreSQL and SQLite). */
final class Version20261126000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hosting: certificates.';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('certificates');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('not_before', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('not_after', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_attempt_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('next_attempt_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_error', 'json', ['notnull' => false]);
        $t->addColumn('last_error_code', 'string', ['length' => 40, 'notnull' => false]);
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('hostname', 'string', ['length' => 253]);
        $t->addColumn('issuer', 'string', ['length' => 30]);
        $t->addColumn('challenge', 'string', ['length' => 10, 'notnull' => false]);
        $t->addColumn('wildcard', 'boolean');
        $t->addColumn('auto_renew', 'boolean');
        $t->addColumn('subscription_id', 'string', ['length' => 26]);
        $t->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['subscription_id'], 'IDX_8D26FB5F9A1887DC');
        $t->addIndex(['environment_id'], 'IDX_8D26FB5F903E3A94');
        $schema->getTable('certificates')->addForeignKeyConstraint('subscriptions', ['subscription_id'], ['id']);
        $schema->getTable('certificates')->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'SET NULL']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('certificates');
    }
}
