<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** External backups (ADR-0016): `backup_targets` (restic repositories incl. FTP/FTPS), `backup_policies`, `backup_runs`, `restore_tests`. */
final class Version20261205000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'backup_targets, backup_policies, backup_runs, restore_tests';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('backup_targets');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('capabilities', 'json');
        $t->addColumn('warnings', 'json');
        $t->addColumn('used_bytes', 'integer', ['notnull' => false]);
        $t->addColumn('snapshot_count', 'integer', ['notnull' => false]);
        $t->addColumn('last_test_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_success_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_check_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_check_result', 'string', ['length' => 10, 'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('type', 'string', ['length' => 20]);
        $t->addColumn('config', 'json');
        $t->addColumn('credentials', 'text');
        $t->addColumn('passphrase', 'text');
        $t->addColumn('object_lock', 'string', ['length' => 20]);
        $t->addColumn('lock_days', 'integer', ['notnull' => false]);
        $t->addColumn('retention_executor', 'string', ['length' => 20]);
        $t->addColumn('limits', 'json');
        $t->addColumn('customer_selectable', 'boolean');
        $t->addColumn('target_usage', 'string', ['length' => 20]);
        $t->addColumn('region_key', 'string', ['length' => 200, 'notnull' => false]);
        $t->addColumn('monthly_cost_estimate', 'json', ['notnull' => false]);
        $t->addColumn('acknowledge_delete_risk', 'boolean');
        $t->setPrimaryKey(['id']);

        $p = $schema->createTable('backup_policies');
        $p->addColumn('id', 'string', ['length' => 26]);
        $p->addColumn('next_run_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('last_run_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('last_success_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('next_restore_test_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('last_restore_test_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('consecutive_failures', 'integer');
        $p->addColumn('created_at', 'datetime_immutable');
        $p->addColumn('name', 'string', ['length' => 80]);
        $p->addColumn('scope_type', 'string', ['length' => 20]);
        $p->addColumn('scope_id', 'string', ['length' => 26, 'notnull' => false]);
        $p->addColumn('customer_id', 'string', ['length' => 26]);
        $p->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $p->addColumn('schedule', 'json');
        $p->addColumn('retention', 'json');
        $p->addColumn('target_ids', 'json');
        $p->addColumn('consistency_hooks', 'json');
        $p->addColumn('restore_test', 'json');
        $p->addColumn('include_databases', 'boolean');
        $p->addColumn('include_mail', 'boolean');
        $p->addColumn('enabled', 'boolean');
        $p->setPrimaryKey(['id']);
        $p->addIndex(['scope_type', 'scope_id']);

        $r = $schema->createTable('backup_runs');
        $r->addColumn('id', 'string', ['length' => 26]);
        $r->addColumn('status', 'string', ['length' => 20]);
        $r->addColumn('restic_snapshot_id', 'string', ['length' => 100, 'notnull' => false]);
        $r->addColumn('size_bytes', 'integer', ['notnull' => false]);
        $r->addColumn('total_bytes', 'integer', ['notnull' => false]);
        $r->addColumn('files_new', 'integer', ['notnull' => false]);
        $r->addColumn('files_changed', 'integer', ['notnull' => false]);
        $r->addColumn('duration_seconds', 'float', ['notnull' => false]);
        $r->addColumn('error_code', 'string', ['length' => 100, 'notnull' => false]);
        $r->addColumn('log', 'json');
        $r->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $r->addColumn('started_at', 'datetime_immutable');
        $r->addColumn('backup_id', 'string', ['length' => 26, 'notnull' => false]);
        $r->addColumn('policy_id', 'string', ['length' => 26]);
        $r->addColumn('target_id', 'string', ['length' => 26]);
        $r->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $r->addColumn('started_by', 'string', ['length' => 20]);
        $r->setPrimaryKey(['id']);
        $r->addIndex(['policy_id', 'started_at']);
        $r->addIndex(['backup_id']);
        $r->addIndex(['target_id']);
        $r->addIndex(['environment_id']);
        $r->addForeignKeyConstraint('backups', ['backup_id'], ['id'], ['onDelete' => 'SET NULL']);
        $r->addForeignKeyConstraint('backup_policies', ['policy_id'], ['id'], ['onDelete' => 'CASCADE']);
        $r->addForeignKeyConstraint('backup_targets', ['target_id'], ['id'], ['onDelete' => 'CASCADE']);
        $r->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'SET NULL']);

        $x = $schema->createTable('restore_tests');
        $x->addColumn('id', 'string', ['length' => 26]);
        $x->addColumn('result', 'string', ['length' => 20]);
        $x->addColumn('checks', 'json');
        $x->addColumn('duration_seconds', 'float', ['notnull' => false]);
        $x->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $x->addColumn('started_at', 'datetime_immutable');
        $x->addColumn('backup_id', 'string', ['length' => 26]);
        $x->addColumn('policy_id', 'string', ['length' => 26, 'notnull' => false]);
        $x->addColumn('target_id', 'string', ['length' => 26, 'notnull' => false]);
        $x->addColumn('started_by', 'string', ['length' => 20]);
        $x->setPrimaryKey(['id']);
        $x->addIndex(['backup_id']);
        $x->addIndex(['policy_id']);
        $x->addIndex(['target_id']);
        $x->addForeignKeyConstraint('backups', ['backup_id'], ['id'], ['onDelete' => 'CASCADE']);
        $x->addForeignKeyConstraint('backup_policies', ['policy_id'], ['id'], ['onDelete' => 'SET NULL']);
        $x->addForeignKeyConstraint('backup_targets', ['target_id'], ['id'], ['onDelete' => 'SET NULL']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('restore_tests');
        $schema->dropTable('backup_runs');
        $schema->dropTable('backup_policies');
        $schema->dropTable('backup_targets');
    }
}
