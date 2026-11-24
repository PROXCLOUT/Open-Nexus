<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Hosting: DNS (providers, zones, records). Written against the Schema API (PostgreSQL and SQLite). */
final class Version20261126000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hosting: DNS (providers, zones, records).';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('dns_providers');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('diagnosis', 'json', ['notnull' => false]);
        $t->addColumn('last_checked_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('type', 'string', ['length' => 20]);
        $t->addColumn('api_token', 'text', ['notnull' => false]);
        $t->addColumn('token_prefix', 'string', ['length' => 8, 'notnull' => false]);
        $t->addColumn('account_id', 'string', ['length' => 100, 'notnull' => false]);
        $t->addColumn('primary_node_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('secondary_node_ids', 'json');
        $t->addColumn('nameservers', 'json');
        $t->addColumn('default_ttl', 'integer', ['notnull' => false]);
        $t->addColumn('is_default', 'boolean');
        $t->setPrimaryKey(['id']);
        $t = $schema->createTable('dns_zones');
        $t->addColumn('delegation', 'json');
        $t->addColumn('dnssec', 'json');
        $t->addColumn('serial', 'integer', ['notnull' => false]);
        $t->addColumn('sync', 'json');
        $t->addColumn('sync_status', 'string', ['length' => 20]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('last_check_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('domain', 'string', ['length' => 253]);
        $t->addColumn('nameservers', 'json');
        $t->addColumn('mail_managed', 'boolean');
        $t->addColumn('subscription_id', 'string', ['length' => 26]);
        $t->addColumn('provider_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['domain'], 'UNIQ_4157406EA7A91E0B');
        $t->addIndex(['subscription_id'], 'IDX_4157406E9A1887DC');
        $t->addIndex(['provider_id'], 'IDX_4157406EA53A8AA');
        $t = $schema->createTable('dns_records');
        $t->addColumn('state', 'string', ['length' => 10]);
        $t->addColumn('job_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 253]);
        $t->addColumn('type', 'string', ['length' => 10]);
        $t->addColumn('value', 'text');
        $t->addColumn('ttl', 'integer');
        $t->addColumn('priority', 'integer', ['notnull' => false]);
        $t->addColumn('weight', 'integer', ['notnull' => false]);
        $t->addColumn('port', 'integer', ['notnull' => false]);
        $t->addColumn('proxied', 'boolean', ['notnull' => false]);
        $t->addColumn('comment', 'string', ['length' => 200, 'notnull' => false]);
        $t->addColumn('managed_by', 'string', ['length' => 20]);
        $t->addColumn('zone_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['zone_id', 'name', 'type'], 'IDX_7DF9D79F2C3FAB5E237E068CDE5729');
        $t->addIndex(['zone_id'], 'IDX_7DF9D79F2C3FAB');
        $schema->getTable('dns_zones')->addForeignKeyConstraint('subscriptions', ['subscription_id'], ['id']);
        $schema->getTable('dns_zones')->addForeignKeyConstraint('dns_providers', ['provider_id'], ['id']);
        $schema->getTable('dns_records')->addForeignKeyConstraint('dns_zones', ['zone_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('dns_records');
        $schema->dropTable('dns_zones');
        $schema->dropTable('dns_providers');
    }
}
