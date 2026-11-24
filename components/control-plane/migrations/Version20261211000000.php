<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Automations and approvals (ADR-0008, Q13): `automations`, `automation_runs`, `automation_approvals`. */
final class Version20261211000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'automations, automation_runs, automation_approvals';
    }

    public function up(Schema $schema): void
    {
        $a = $schema->createTable('automations');
        $a->addColumn('id', 'string', ['length' => 26]);
        $a->addColumn('version', 'integer');
        $a->addColumn('created_at', 'datetime_immutable');
        $a->addColumn('updated_at', 'datetime_immutable');
        $a->addColumn('trigger_type', 'string', ['length' => 20]);
        $a->addColumn('webhook_token', 'string', ['length' => 64, 'notnull' => false]);
        $a->addColumn('webhook_secret', 'text', ['notnull' => false]);
        $a->addColumn('last_tick', 'string', ['length' => 12, 'notnull' => false]);
        $a->addColumn('last_run_at', 'datetime_immutable', ['notnull' => false]);
        $a->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $a->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $a->addColumn('name', 'string', ['length' => 120]);
        $a->addColumn('description', 'string', ['length' => 1000, 'notnull' => false]);
        $a->addColumn('enabled', 'boolean');
        $a->addColumn('trigger_def', 'json');
        $a->addColumn('steps', 'json');
        $a->addColumn('created_by', 'string', ['length' => 180]);
        $a->addColumn('owner_id', 'string', ['length' => 26]);
        $a->setPrimaryKey(['id']);
        $a->addIndex(['subscription_id']);
        $a->addIndex(['trigger_type', 'enabled']);
        $a->addUniqueIndex(['webhook_token']);

        $r = $schema->createTable('automation_runs');
        $r->addColumn('id', 'string', ['length' => 26]);
        $r->addColumn('status', 'string', ['length' => 20]);
        $r->addColumn('started_at', 'datetime_immutable');
        $r->addColumn('updated_at', 'datetime_immutable');
        $r->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $r->addColumn('next_step', 'integer');
        $r->addColumn('error', 'json', ['notnull' => false]);
        $r->addColumn('steps', 'json');
        $r->addColumn('resume_at', 'datetime_immutable', ['notnull' => false]);
        $r->addColumn('claimed_at', 'datetime_immutable', ['notnull' => false]);
        $r->addColumn('automation_id', 'string', ['length' => 26]);
        $r->addColumn('automation_version', 'integer');
        $r->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $r->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $r->addColumn('definition', 'json');
        $r->addColumn('trigger_type', 'string', ['length' => 20]);
        $r->addColumn('event_key', 'string', ['length' => 100, 'notnull' => false]);
        $r->addColumn('trigger_params', 'json');
        $r->addColumn('depth', 'integer');
        $r->addColumn('retry_of', 'string', ['length' => 26, 'notnull' => false]);
        $r->addColumn('idempotency_key', 'string', ['length' => 120, 'notnull' => false]);
        $r->addColumn('started_by', 'string', ['length' => 180, 'notnull' => false]);
        $r->setPrimaryKey(['id']);
        $r->addIndex(['automation_id', 'started_at']);
        $r->addIndex(['status']);
        $r->addUniqueIndex(['idempotency_key']);

        $p = $schema->createTable('automation_approvals');
        $p->addColumn('id', 'string', ['length' => 26]);
        $p->addColumn('status', 'string', ['length' => 20]);
        $p->addColumn('requested_at', 'datetime_immutable');
        $p->addColumn('decided_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('decided_by', 'string', ['length' => 180, 'notnull' => false]);
        $p->addColumn('decision_comment', 'string', ['length' => 1000, 'notnull' => false]);
        $p->addColumn('run_id', 'string', ['length' => 26]);
        $p->addColumn('automation_id', 'string', ['length' => 26]);
        $p->addColumn('automation_name', 'string', ['length' => 120]);
        $p->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $p->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $p->addColumn('step_id', 'string', ['length' => 32]);
        $p->addColumn('message', 'string', ['length' => 1000]);
        $p->addColumn('plan', 'json', ['notnull' => false]);
        $p->addColumn('expires_at', 'datetime_immutable');
        $p->setPrimaryKey(['id']);
        $p->addIndex(['status', 'expires_at']);
        $p->addIndex(['run_id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('automation_approvals');
        $schema->dropTable('automation_runs');
        $schema->dropTable('automations');
    }
}
