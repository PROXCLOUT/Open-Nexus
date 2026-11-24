<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Store editor (ADR-0018): `store_items`, `store_item_versions`; extension installations keep inputs, service and last script run. */
final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'store_items, store_item_versions; extension_installations: inputs, service_id, last_script';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('store_items');
        $t->addColumn('id', 'string', ['length' => 100]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('published_version', 'string', ['length' => 40, 'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('description', 'text', ['notnull' => false]);
        $t->addColumn('icon', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('category', 'string', ['length' => 20]);
        $t->addColumn('visibility', 'json');
        $t->addColumn('head_version', 'string', ['length' => 40]);
        $t->addColumn('created_by', 'string', ['length' => 255]);
        $t->setPrimaryKey(['id']);

        $t = $schema->createTable('store_item_versions');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('digest', 'string', ['length' => 100]);
        $t->addColumn('sealed', 'boolean');
        $t->addColumn('published_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('item_id', 'string', ['length' => 100]);
        $t->addColumn('version', 'string', ['length' => 40]);
        $t->addColumn('content', 'json');
        $t->addColumn('changelog', 'text', ['notnull' => false]);
        $t->addColumn('created_by', 'string', ['length' => 255]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['item_id', 'version']);

        $t = $schema->getTable('extension_installations');
        $t->addColumn('inputs', 'json', ['notnull' => false]);
        $t->addColumn('service_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('last_script', 'json', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('store_item_versions');
        $schema->dropTable('store_items');
        $t = $schema->getTable('extension_installations');
        $t->dropColumn('inputs');
        $t->dropColumn('service_id');
        $t->dropColumn('last_script');
    }
}
