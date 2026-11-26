<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ADR-0025 phase 1: provider zone id/status and record metadata for DNS (Cloudflare), zone snapshots. */
final class Version20261226000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'dns_zones provider fields, dns_records metadata, dns_zone_snapshots';
    }

    public function up(Schema $schema): void
    {
        $z = $schema->getTable('dns_zones');
        $z->addColumn('provider_zone_id', 'string', ['length' => 64, 'notnull' => false]);
        $z->addColumn('provider_status', 'string', ['length' => 12, 'default' => 'active']);
        $z->addColumn('last_reconciled_at', 'datetime_immutable', ['notnull' => false]);
        $z->addColumn('last_sync_error', 'string', ['length' => 60, 'notnull' => false]);
        $z->addColumn('managed_provider_ids', 'json', ['default' => '[]']);

        $r = $schema->getTable('dns_records');
        $r->addColumn('provider_record_id', 'string', ['length' => 64, 'notnull' => false]);
        $r->addColumn('template_id', 'string', ['length' => 26, 'notnull' => false]);
        $r->addColumn('template_version', 'integer', ['notnull' => false]);
        $r->addColumn('is_custom', 'boolean', ['default' => false]);
        $r->addColumn('is_locked', 'boolean', ['default' => false]);
        $r->addColumn('sync_enabled', 'boolean', ['default' => true]);
        $r->addColumn('last_synced_at', 'datetime_immutable', ['notnull' => false]);
        $r->addColumn('drift', 'string', ['length' => 10, 'notnull' => false]);

        $s = $schema->createTable('dns_zone_snapshots');
        $s->addColumn('id', 'string', ['length' => 26]);
        $s->addColumn('zone_id', 'string', ['length' => 26]);
        $s->addColumn('reason', 'string', ['length' => 20]);
        $s->addColumn('records', 'json');
        $s->addColumn('created_by', 'string', ['length' => 190, 'notnull' => false]);
        $s->addColumn('created_at', 'datetime_immutable');
        $s->setPrimaryKey(['id']);
        $s->addIndex(['zone_id', 'created_at']);
        $s->addForeignKeyConstraint('dns_zones', ['zone_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function postUp(Schema $schema): void
    {
        // records that exist today were made by hand or by the platform's own modules: user and external-looking ones count as custom
        $this->connection->executeStatement("UPDATE dns_records SET is_custom = TRUE WHERE managed_by = 'user'");
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('dns_zone_snapshots');
        foreach (['provider_record_id', 'template_id', 'template_version', 'is_custom', 'is_locked', 'sync_enabled', 'last_synced_at', 'drift'] as $c) {
            $schema->getTable('dns_records')->dropColumn($c);
        }
        foreach (['provider_zone_id', 'provider_status', 'last_reconciled_at', 'last_sync_error', 'managed_provider_ids'] as $c) {
            $schema->getTable('dns_zones')->dropColumn($c);
        }
    }
}
