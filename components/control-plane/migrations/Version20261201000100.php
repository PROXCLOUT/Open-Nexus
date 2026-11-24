<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Access switches (`service_plans.access`, `subscriptions.access_overrides`) and cron jobs (`cron_jobs`, `cron_runs`). */
final class Version20261201000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Access switches of plans and subscriptions; cron_jobs, cron_runs';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('service_plans')->addColumn('access', 'json', ['notnull' => false]);
        $schema->getTable('subscriptions')->addColumn('access_overrides', 'json', ['notnull' => false]);

        $j = $schema->createTable('cron_jobs');
        $j->addColumn('id', 'string', ['length' => 26]);
        $j->addColumn('environment_id', 'string', ['length' => 26]);
        $j->addColumn('name', 'string', ['length' => 60]);
        $j->addColumn('schedule', 'string', ['length' => 200]);
        $j->addColumn('command', 'string', ['length' => 2000]);
        $j->addColumn('timezone', 'string', ['length' => 64]);
        $j->addColumn('service_id', 'string', ['length' => 26, 'notnull' => false]);
        $j->addColumn('enabled', 'boolean');
        $j->addColumn('notify_on_failure', 'boolean');
        $j->addColumn('timeout_seconds', 'integer');
        $j->addColumn('last_run_at', 'datetime_immutable', ['notnull' => false]);
        $j->addColumn('last_exit_code', 'integer', ['notnull' => false]);
        $j->addColumn('last_tick', 'string', ['length' => 12, 'notnull' => false]);
        $j->addColumn('created_at', 'datetime_immutable');
        $j->setPrimaryKey(['id']);
        $j->addIndex(['environment_id']);
        $j->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);

        $r = $schema->createTable('cron_runs');
        $r->addColumn('id', 'string', ['length' => 26]);
        $r->addColumn('job_id', 'string', ['length' => 26]);
        $r->addColumn('run_trigger', 'string', ['length' => 10]);
        $r->addColumn('started_at', 'datetime_immutable');
        $r->addColumn('duration_ms', 'integer');
        $r->addColumn('exit_code', 'integer');
        $r->addColumn('output_tail', 'text');
        $r->setPrimaryKey(['id']);
        $r->addIndex(['job_id', 'started_at']);
        $r->addForeignKeyConstraint('cron_jobs', ['job_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('cron_runs');
        $schema->dropTable('cron_jobs');
        $schema->getTable('subscriptions')->dropColumn('access_overrides');
        $schema->getTable('service_plans')->dropColumn('access');
    }
}
