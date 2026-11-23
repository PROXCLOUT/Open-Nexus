<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notification delivery: user settings, webhooks, delivery log';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('users')->addColumn('notification_settings', 'json', ['notnull' => false]);

        $hooks = $schema->createTable('webhooks');
        $hooks->addColumn('id', 'string', ['length' => 26]);
        $hooks->addColumn('project_id', 'string', ['length' => 26, 'notnull' => false]);
        $hooks->addColumn('url', 'string', ['length' => 2048]);
        $hooks->addColumn('secret', 'string', ['length' => 100]);
        $hooks->addColumn('events', 'json');
        $hooks->addColumn('created_at', 'datetime_immutable');
        $hooks->addColumn('last_attempt_at', 'datetime_immutable', ['notnull' => false]);
        $hooks->addColumn('last_ok', 'boolean', ['notnull' => false]);
        $hooks->addColumn('last_http_status', 'integer', ['notnull' => false]);
        $hooks->addColumn('last_error', 'string', ['length' => 100, 'notnull' => false]);
        $hooks->addColumn('consecutive_failures', 'integer');
        $hooks->setPrimaryKey(['id']);
        $hooks->addIndex(['project_id']);

        $deliveries = $schema->createTable('notification_deliveries');
        $deliveries->addColumn('id', 'string', ['length' => 26]);
        $deliveries->addColumn('notification_id', 'string', ['length' => 26]);
        $deliveries->addColumn('channel', 'string', ['length' => 20]);
        $deliveries->addColumn('recipient', 'string', ['length' => 26]);
        $deliveries->addColumn('delivered_at', 'datetime_immutable');
        $deliveries->setPrimaryKey(['id']);
        $deliveries->addUniqueIndex(['notification_id', 'channel', 'recipient']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('notification_deliveries');
        $schema->dropTable('webhooks');
        $schema->getTable('users')->dropColumn('notification_settings');
    }
}
