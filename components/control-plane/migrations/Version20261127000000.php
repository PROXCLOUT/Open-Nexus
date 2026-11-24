<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Monitoring (ADR-0016): monitors, results, locations, incidents, alert rules. */
final class Version20261127000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Monitoring: monitors, monitor_results, monitor_locations, incidents, alert_rules';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('monitors');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 16]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('last_check_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_change_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_probe_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_run_request_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('tls_warned_on', 'string', ['length' => 10, 'notnull' => false]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('type', 'string', ['length' => 16]);
        $t->addColumn('spec', 'json');
        $t->addColumn('scope_type', 'string', ['length' => 16]);
        $t->addColumn('scope_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('project_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('interval_seconds', 'integer');
        $t->addColumn('locations', 'json');
        $t->addColumn('failures_before_down', 'integer');
        $t->addColumn('managed', 'boolean');
        $t->addColumn('paused', 'boolean');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['subscription_id'], 'IDX_863DAD3D9A1887DC');
        $t->addIndex(['scope_type', 'scope_id'], 'IDX_863DAD3D3159C776682B5931');

        $t = $schema->createTable('monitor_results');
        $t->addColumn('id', 'integer', ['autoincrement' => true]);
        $t->addColumn('monitor_id', 'string', ['length' => 26]);
        $t->addColumn('location_id', 'string', ['length' => 26]);
        $t->addColumn('ts', 'integer');
        $t->addColumn('ok', 'boolean');
        $t->addColumn('response_ms', 'integer', ['notnull' => false]);
        $t->addColumn('status_code', 'integer', ['notnull' => false]);
        $t->addColumn('error_key', 'string', ['length' => 20, 'notnull' => false]);
        $t->addColumn('tls_days_left', 'integer', ['notnull' => false]);
        $t->addColumn('manual', 'boolean');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['ts'], 'IDX_CCCFC07FC3868E8B');
        $t->addUniqueIndex(['monitor_id', 'location_id', 'ts'], 'UNIQ_CCCFC07F4CE1C90264D218EC3868E8B');

        $t = $schema->createTable('monitor_locations');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('last_seen_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('agent_version', 'string', ['length' => 40, 'notnull' => false]);
        $t->addColumn('status', 'string', ['length' => 16]);
        $t->addColumn('silent_notified_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('name', 'string', ['length' => 60]);
        $t->addColumn('kind', 'string', ['length' => 16]);
        $t->addColumn('region', 'string', ['length' => 40, 'notnull' => false]);
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('token_hash', 'string', ['length' => 64, 'notnull' => false]);
        $t->addColumn('token_prefix', 'string', ['length' => 16, 'notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['token_hash'], 'UNIQ_ADEC4F6BB3BC57DA');

        $t = $schema->createTable('incidents');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('state', 'string', ['length' => 16]);
        $t->addColumn('acknowledged_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('acknowledged_by', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('resolved_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('note', 'string', ['length' => 500, 'notnull' => false]);
        $t->addColumn('last_notified_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('source_type', 'string', ['length' => 16]);
        $t->addColumn('source_id', 'string', ['length' => 26]);
        $t->addColumn('severity', 'string', ['length' => 16]);
        $t->addColumn('source_name', 'string', ['length' => 80]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('started_at', 'datetime_immutable');
        $t->addColumn('affected_locations', 'json');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['source_type', 'source_id'], 'IDX_E65135D08D54D22A953C1C61');
        $t->addIndex(['subscription_id'], 'IDX_E65135D09A1887DC');

        $t = $schema->createTable('alert_rules');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('state', 'string', ['length' => 8]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('last_fired_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('breaching_since', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('incident_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('condition', 'json');
        $t->addColumn('severity', 'string', ['length' => 16]);
        $t->addColumn('channels', 'json');
        $t->addColumn('quiet_hours', 'json', ['notnull' => false]);
        $t->addColumn('repeat_minutes', 'integer');
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('enabled', 'boolean');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['subscription_id'], 'IDX_63C06ED79A1887DC');
    }

    public function down(Schema $schema): void
    {
        foreach (['alert_rules', 'incidents', 'monitor_locations', 'monitor_results', 'monitors'] as $table) {
            $schema->dropTable($table);
        }
    }
}
