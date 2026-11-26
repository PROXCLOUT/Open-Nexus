<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ADR-0025 phase 4: Cloudflare Tunnels of an account and their public hostnames (DNS record and route, each with its own state). */
final class Version20261226000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'dns_tunnels, dns_tunnel_hostnames';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('dns_tunnels');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('provider_id', 'string', ['length' => 26]);
        $t->addColumn('tunnel_id', 'string', ['length' => 36]);
        $t->addColumn('name', 'string', ['length' => 120]);
        $t->addColumn('status', 'string', ['length' => 12]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('last_sync_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_error', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['provider_id', 'tunnel_id']);
        $t->addForeignKeyConstraint('dns_providers', ['provider_id'], ['id']);

        $h = $schema->createTable('dns_tunnel_hostnames');
        $h->addColumn('id', 'string', ['length' => 26]);
        $h->addColumn('tunnel_id', 'string', ['length' => 26]);
        $h->addColumn('zone_id', 'string', ['length' => 26]);
        $h->addColumn('hostname', 'string', ['length' => 253]);
        $h->addColumn('service', 'string', ['length' => 255]);
        $h->addColumn('dns_state', 'string', ['length' => 10]);
        $h->addColumn('ingress_state', 'string', ['length' => 10]);
        $h->addColumn('dns_record_id', 'string', ['length' => 26, 'notnull' => false]);
        $h->addColumn('last_sync_at', 'datetime_immutable', ['notnull' => false]);
        $h->addColumn('last_error', 'string', ['length' => 60, 'notnull' => false]);
        $h->addColumn('created_at', 'datetime_immutable');
        $h->setPrimaryKey(['id']);
        $h->addUniqueIndex(['hostname']);
        $h->addForeignKeyConstraint('dns_tunnels', ['tunnel_id'], ['id'], ['onDelete' => 'CASCADE']);
        $h->addForeignKeyConstraint('dns_zones', ['zone_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('dns_tunnel_hostnames');
        $schema->dropTable('dns_tunnels');
    }
}
