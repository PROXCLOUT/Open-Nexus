<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Malware scan (ClamAV/YARA, contracts/security-ops.md section 4): scans, findings, quarantine, allowlist, schedules, report exports. */
final class Version20261203000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'malware_scans, malware_findings, malware_quarantine_files, malware_allowlist, malware_schedules, malware_exports';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('malware_scans');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('partial', 'boolean');
        $t->addColumn('cancel_requested', 'boolean');
        $t->addColumn('measurements', 'json', ['notnull' => false]);
        $t->addColumn('signatures', 'json');
        $t->addColumn('progress', 'json', ['notnull' => false]);
        $t->addColumn('error_code', 'string', ['length' => 100, 'notnull' => false]);
        $t->addColumn('job_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('infected_count', 'integer');
        $t->addColumn('quarantined_count', 'integer');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('started_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('scope_type', 'string', ['length' => 16]);
        $t->addColumn('scope_id', 'string', ['length' => 26]);
        $t->addColumn('scope_name', 'string', ['length' => 120, 'notnull' => false]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('project_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('node_id', 'string', ['length' => 26]);
        $t->addColumn('trigger_kind', 'string', ['length' => 16]);
        $t->addColumn('schedule_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('on_finding', 'string', ['length' => 20]);
        $t->addColumn('paths', 'json');
        $t->addColumn('exclude', 'json');
        $t->addColumn('max_file_size_mb', 'integer', ['notnull' => false]);
        $t->addColumn('engines', 'json');
        $t->addColumn('notify', 'json');
        $t->addColumn('report_format', 'string', ['length' => 8, 'notnull' => false]);
        $t->addColumn('created_by', 'string', ['length' => 255]);
        $t->addColumn('options', 'json');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['subscription_id']);
        $t->addIndex(['scope_type', 'scope_id']);
        $t->addIndex(['created_at']);

        $t = $schema->createTable('malware_findings');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('action', 'string', ['length' => 16]);
        $t->addColumn('quarantine_file_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('scan_id', 'string', ['length' => 26]);
        $t->addColumn('path', 'string', ['length' => 1024]);
        $t->addColumn('signature', 'string', ['length' => 160]);
        $t->addColumn('engine', 'string', ['length' => 8]);
        $t->addColumn('severity', 'string', ['length' => 12]);
        $t->addColumn('sha256', 'string', ['length' => 64]);
        $t->addColumn('size_bytes', 'integer');
        $t->addColumn('modified_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('allowlisted', 'boolean');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['scan_id']);

        $t = $schema->createTable('malware_quarantine_files');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 16]);
        $t->addColumn('quarantined_at', 'datetime_immutable');
        $t->addColumn('expires_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('scan_id', 'string', ['length' => 26]);
        $t->addColumn('customer_id', 'string', ['length' => 26]);
        $t->addColumn('subscription_id', 'string', ['length' => 26]);
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->addColumn('path', 'string', ['length' => 1024]);
        $t->addColumn('size_bytes', 'integer');
        $t->addColumn('sha256', 'string', ['length' => 64]);
        $t->addColumn('signature', 'string', ['length' => 160]);
        $t->addColumn('nexusd_id', 'string', ['length' => 80]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['subscription_id']);
        $t->addIndex(['environment_id']);

        $t = $schema->createTable('malware_allowlist');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('sha256', 'string', ['length' => 64, 'notnull' => false]);
        $t->addColumn('signature', 'string', ['length' => 120, 'notnull' => false]);
        $t->addColumn('scope_type', 'string', ['length' => 16]);
        $t->addColumn('scope_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('project_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('reason', 'text');
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('created_by', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['sha256']);
        $t->addIndex(['subscription_id']);

        $t = $schema->createTable('malware_schedules');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('next_run_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_run_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_full_scan_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_scan_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('last_status', 'string', ['length' => 20, 'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('cron', 'string', ['length' => 120]);
        $t->addColumn('scope_type', 'string', ['length' => 16]);
        $t->addColumn('scope_id', 'string', ['length' => 26]);
        $t->addColumn('scope_name', 'string', ['length' => 120, 'notnull' => false]);
        $t->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('project_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('paths', 'json');
        $t->addColumn('exclude', 'json');
        $t->addColumn('max_file_size_mb', 'integer', ['notnull' => false]);
        $t->addColumn('on_finding', 'string', ['length' => 20]);
        $t->addColumn('auto_quarantine_acknowledged', 'boolean');
        $t->addColumn('notify', 'json');
        $t->addColumn('notify_on', 'string', ['length' => 12]);
        $t->addColumn('report_format', 'string', ['length' => 8, 'notnull' => false]);
        $t->addColumn('jitter_minutes', 'integer');
        $t->addColumn('created_by', 'string', ['length' => 255]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['subscription_id']);
        $t->addIndex(['next_run_at']);

        $t = $schema->createTable('malware_exports');
        $t->addColumn('token_hash', 'string', ['length' => 64]);
        $t->addColumn('used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('scan_id', 'string', ['length' => 26]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('format', 'string', ['length' => 8]);
        $t->addColumn('filename', 'string', ['length' => 120]);
        $t->addColumn('content_type', 'string', ['length' => 40]);
        $t->addColumn('content', 'text');
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->setPrimaryKey(['token_hash']);
        $t->addIndex(['expires_at']);
    }

    public function down(Schema $schema): void
    {
        foreach (['malware_exports', 'malware_schedules', 'malware_allowlist', 'malware_quarantine_files', 'malware_findings', 'malware_scans'] as $table) {
            $schema->dropTable($table);
        }
    }
}
