<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

/** Integrations and service accounts (ADR-0013, Q15): connections, secrets, routes, deliveries, actions, subscriptions, cards, external refs, service accounts and tokens. */
final class Version20261213000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'integrations, integration_secrets, integration_routes, integration_deliveries, integration_actions, integration_subscriptions, integration_cards, external_refs, service_accounts, service_account_tokens';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('integrations');
        $this->id($t);
        $t->addColumn('version', 'integer');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->addColumn('state', 'string', ['length' => 12]);
        $t->addColumn('status_data', 'json');
        $t->addColumn('item_key', 'string', ['length' => 31]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('description', 'string', ['length' => 1000, 'notnull' => false]);
        $t->addColumn('template_id', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('base_url', 'string', ['length' => 2048]);
        $t->addColumn('health_path', 'string', ['length' => 500, 'notnull' => false]);
        $t->addColumn('egress', 'json');
        $t->addColumn('auth', 'json');
        $t->addColumn('default_headers', 'json');
        $t->addColumn('timeout_seconds', 'integer');
        $t->addColumn('rate_limit', 'json');
        $t->addColumn('retention_days', 'integer');
        $t->addColumn('sso', 'json');
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('created_by', 'string', ['length' => 180]);
        $t->addUniqueIndex(['item_key']);

        $t = $schema->createTable('integration_secrets');
        $this->id($t);
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->addColumn('last_used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('integration_id', 'string', ['length' => 26]);
        $t->addColumn('name', 'string', ['length' => 32]);
        $t->addColumn('value_enc', 'text');
        $t->addUniqueIndex(['integration_id', 'name']);

        foreach (['integration_routes' => ['last_delivery_at'], 'integration_actions' => ['last_call_at'], 'integration_cards' => [], 'integration_subscriptions' => []] as $name => $times) {
            $t = $schema->createTable($name);
            $this->id($t);
            $t->addColumn('created_at', 'datetime_immutable');
            $t->addColumn('updated_at', 'datetime_immutable');
            $t->addColumn('integration_id', 'string', ['length' => 26]);
            $t->addColumn('item_key', 'string', ['length' => 31]);
            $t->addColumn('def', 'json');
            $t->addColumn('enabled', 'boolean');
            foreach ($times as $column) {
                $t->addColumn($column, 'datetime_immutable', ['notnull' => false]);
            }
            $name === 'integration_actions' && $t->addColumn('last_status', 'integer', ['notnull' => false]);
            $name === 'integration_subscriptions' ? $t->addIndex(['integration_id']) : $t->addUniqueIndex(['integration_id', 'item_key']);
            $name === 'integration_subscriptions' && $t->addColumn('last_delivery', 'json', ['notnull' => false]);
        }

        $t = $schema->createTable('integration_deliveries');
        $this->id($t);
        $t->addColumn('received_at', 'datetime_immutable');
        $t->addColumn('status', 'string', ['length' => 12]);
        $t->addColumn('verification', 'json');
        $t->addColumn('dedupe_key', 'string', ['length' => 200, 'notnull' => false]);
        $t->addColumn('duplicate_of', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('event_key', 'string', ['length' => 160, 'notnull' => false]);
        $t->addColumn('error', 'json', ['notnull' => false]);
        $t->addColumn('source_ip', 'string', ['length' => 45, 'notnull' => false]);
        $t->addColumn('request_id', 'string', ['length' => 64]);
        $t->addColumn('size_bytes', 'integer');
        $t->addColumn('duration_ms', 'integer', ['notnull' => false]);
        $t->addColumn('redelivery_of', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('payload', 'json', ['notnull' => false]);
        $t->addColumn('raw_enc', 'text', ['notnull' => false]);
        $t->addColumn('integration_id', 'string', ['length' => 26]);
        $t->addColumn('route_key', 'string', ['length' => 31]);
        $t->addIndex(['integration_id', 'received_at']);
        $t->addIndex(['integration_id', 'route_key', 'dedupe_key']);

        $t = $schema->createTable('external_refs');
        $this->id($t);
        $t->addColumn('linked_at', 'datetime_immutable');
        $t->addColumn('integration_id', 'string', ['length' => 26]);
        $t->addColumn('resource_type', 'string', ['length' => 20]);
        $t->addColumn('resource_id', 'string', ['length' => 26]);
        $t->addColumn('external_id', 'string', ['length' => 200]);
        $t->addColumn('url', 'string', ['length' => 500, 'notnull' => false]);
        $t->addIndex(['resource_type', 'resource_id']);
        $t->addUniqueIndex(['integration_id', 'resource_type', 'external_id']);
        $t->addUniqueIndex(['integration_id', 'resource_type', 'resource_id']);

        $t = $schema->createTable('service_accounts');
        $this->id($t);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->addColumn('last_used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('description', 'string', ['length' => 500, 'notnull' => false]);
        $t->addColumn('integration_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('capabilities', 'json');
        $t->addColumn('scope', 'json');
        $t->addColumn('ip_allowlist', 'json');
        $t->addColumn('token_ttl_max', 'integer');
        $t->addColumn('rate_limit_per_minute', 'integer');
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('creator_id', 'string', ['length' => 26]);
        $t->addColumn('created_by', 'string', ['length' => 180]);

        $t = $schema->createTable('service_account_tokens');
        $this->id($t);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('revoked_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_used_ip', 'string', ['length' => 45, 'notnull' => false]);
        $t->addColumn('reminder_sent_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('service_account_id', 'string', ['length' => 26]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('prefix', 'string', ['length' => 16]);
        $t->addColumn('token_hash', 'string', ['length' => 64]);
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('rotation_reminder_at', 'datetime_immutable', ['notnull' => false]);
        $t->addIndex(['service_account_id']);
        $t->addUniqueIndex(['token_hash']);
    }

    public function down(Schema $schema): void
    {
        foreach (['service_account_tokens', 'service_accounts', 'external_refs', 'integration_deliveries', 'integration_subscriptions', 'integration_cards', 'integration_actions', 'integration_routes', 'integration_secrets', 'integrations'] as $table) {
            $schema->dropTable($table);
        }
    }

    private function id(Table $t): void
    {
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
    }
}
