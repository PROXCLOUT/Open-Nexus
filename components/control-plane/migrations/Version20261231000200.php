<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Public TCP/UDP ports of a service (`service_ports`): the desired state behind nexusd `port.set`. The limit `maxPublicPorts` needs no
 * column (limits are JSON on the plan and the subscription, a missing value means 0 = feature off).
 */
final class Version20261231000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_ports';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('service_ports');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('service_id', 'string', ['length' => 26]);
        $t->addColumn('protocol', 'string', ['length' => 3]);
        $t->addColumn('public_port', 'integer');
        $t->addColumn('target_port', 'integer');
        $t->addColumn('name', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['service_id']);
        $t->addUniqueIndex(['service_id', 'protocol', 'target_port']);
        $t->addForeignKeyConstraint('services', ['service_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('service_ports');
    }
}
