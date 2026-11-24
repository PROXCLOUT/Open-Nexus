<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Server domains and temporary addresses (ADR-0019): `server_domains`, `domains.server_domain_id|expires_at|expiry_notified_at|auto_issued`. */
final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'server_domains; domains: server_domain_id, expires_at, expiry_notified_at, auto_issued';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('server_domains');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('node_id', 'string', ['length' => 26]);
        $t->addColumn('hostname', 'string', ['length' => 253]);
        $t->addColumn('dns_provider_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('purpose', 'string', ['length' => 20]);
        $t->addColumn('is_default', 'boolean');
        $t->addColumn('customer_selectable', 'boolean');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('zone', 'string', ['length' => 253, 'notnull' => false]);
        $t->addColumn('verification_token', 'string', ['length' => 64, 'notnull' => false]);
        $t->addColumn('record', 'json');
        $t->addColumn('certificate', 'json');
        $t->addColumn('last_error_code', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('started_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('checked_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['hostname']);
        $t->addIndex(['node_id']);
        $t->addForeignKeyConstraint('nodes', ['node_id'], ['id'], ['onDelete' => 'CASCADE']);

        $d = $schema->getTable('domains');
        $d->addColumn('server_domain_id', 'string', ['length' => 26, 'notnull' => false]);
        $d->addColumn('expires_at', 'datetime_immutable', ['notnull' => false]);
        $d->addColumn('expiry_notified_at', 'datetime_immutable', ['notnull' => false]);
        $d->addColumn('auto_issued', 'boolean', ['default' => false]);
        $d->addIndex(['server_domain_id']);
    }

    public function down(Schema $schema): void
    {
        $d = $schema->getTable('domains');
        $d->dropColumn('server_domain_id');
        $d->dropColumn('expires_at');
        $d->dropColumn('expiry_notified_at');
        $d->dropColumn('auto_issued');
        $schema->dropTable('server_domains');
    }
}
