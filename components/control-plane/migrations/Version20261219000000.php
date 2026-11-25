<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Store entries get a price with entitlements; paid installations are recorded as charges. */
final class Version20261219000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'store_items.pricing, store_charges';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('store_items')->addColumn('pricing', 'json', ['notnull' => false]);

        $c = $schema->createTable('store_charges');
        $c->addColumn('id', 'string', ['length' => 26]);
        $c->addColumn('status', 'string', ['length' => 10]);
        $c->addColumn('provider_ref', 'string', ['length' => 80, 'notnull' => false]);
        $c->addColumn('subject_id', 'string', ['length' => 26, 'notnull' => false]);
        $c->addColumn('created_at', 'datetime_immutable');
        $c->addColumn('released_at', 'datetime_immutable', ['notnull' => false]);
        $c->addColumn('customer_id', 'string', ['length' => 26]);
        $c->addColumn('subscription_id', 'string', ['length' => 26]);
        $c->addColumn('item_id', 'string', ['length' => 100]);
        $c->addColumn('item_name', 'string', ['length' => 80]);
        $c->addColumn('subject_type', 'string', ['length' => 10]);
        $c->addColumn('amount', 'integer');
        $c->addColumn('currency', 'string', ['length' => 3]);
        $c->addColumn('billing_interval', 'string', ['length' => 8]);
        $c->setPrimaryKey(['id']);
        $c->addIndex(['customer_id', 'status']);
        $c->addIndex(['subject_type', 'subject_id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('store_charges');
        $schema->getTable('store_items')->dropColumn('pricing');
    }
}
