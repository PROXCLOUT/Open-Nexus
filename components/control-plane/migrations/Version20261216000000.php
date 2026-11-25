<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Situation centre (Q18): local GeoIP tables (DB-IP Lite) and one-time download tickets of backups and evidence. */
final class Version20261216000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'geoip_country, geoip_asn, download_tickets';
    }

    public function up(Schema $schema): void
    {
        $c = $schema->createTable('geoip_country');
        $c->addColumn('start_key', 'string', ['length' => 32]);
        $c->addColumn('end_key', 'string', ['length' => 32]);
        $c->addColumn('country', 'string', ['length' => 2]);
        $c->setPrimaryKey(['start_key']);

        $a = $schema->createTable('geoip_asn');
        $a->addColumn('start_key', 'string', ['length' => 32]);
        $a->addColumn('end_key', 'string', ['length' => 32]);
        $a->addColumn('asn', 'integer');
        $a->addColumn('name', 'string', ['length' => 200]);
        $a->setPrimaryKey(['start_key']);

        $d = $schema->createTable('download_tickets');
        $d->addColumn('token_hash', 'string', ['length' => 64]);
        $d->addColumn('kind', 'string', ['length' => 12]);
        $d->addColumn('resource_id', 'string', ['length' => 26]);
        $d->addColumn('user_id', 'string', ['length' => 26]);
        $d->addColumn('node_id', 'string', ['length' => 26]);
        $d->addColumn('export_id', 'string', ['length' => 80]);
        $d->addColumn('transfer_token', 'string', ['length' => 600]);
        $d->addColumn('sha256', 'string', ['length' => 80]);
        $d->addColumn('size_bytes', 'integer');
        $d->addColumn('file_name', 'string', ['length' => 120]);
        $d->addColumn('expires_at', 'datetime_immutable');
        $d->addColumn('created_at', 'datetime_immutable');
        $d->addColumn('used_at', 'datetime_immutable', ['notnull' => false]);
        $d->setPrimaryKey(['token_hash']);
        $d->addIndex(['expires_at']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('download_tickets');
        $schema->dropTable('geoip_asn');
        $schema->dropTable('geoip_country');
    }
}
