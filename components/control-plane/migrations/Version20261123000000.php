<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Written against the Schema API so it runs on PostgreSQL (production) and SQLite (dev/test). */
final class Version20261123000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Initial schema';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('users');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('email', 'string', ['length' => 255]);
        $t->addColumn('password_hash', 'string', ['length' => 255]);
        $t->addColumn('name', 'string', ['length' => 255]);
        $t->addColumn('locale', 'string', ['length' => 5]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['email']);

        $t = $schema->createTable('api_tokens');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('token_hash', 'string', ['length' => 64]);
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['token_hash']);
        $t->addIndex(['user_id']);

        $t = $schema->createTable('snapshots');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('nexusd_id', 'string', ['length' => 100]);
        $t->addColumn('label', 'string', ['length' => 255]);
        $t->addColumn('kind', 'string', ['length' => 20]);
        $t->addColumn('size_bytes', 'integer');
        $t->addColumn('job_id', 'string', ['length' => 26,'notnull' => false]);
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['job_id', 'kind']);
        $t->addIndex(['project_id']);

        $t = $schema->createTable('notifications');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('i18n_key', 'string', ['length' => 100]);
        $t->addColumn('params', 'json');
        $t->addColumn('severity', 'string', ['length' => 20]);
        $t->addColumn('audience', 'string', ['length' => 20]);
        $t->addColumn('project_id', 'string', ['length' => 26,'notnull' => false]);
        $t->addColumn('link', 'string', ['length' => 255,'notnull' => false]);
        $t->addColumn('dedupe_key', 'string', ['length' => 255,'notnull' => false]);
        $t->addColumn('resolved_at', 'datetime_immutable', ['notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['dedupe_key']);

        $t = $schema->createTable('system_settings');
        $t->addColumn('name', 'string', ['length' => 100]);
        $t->addColumn('value', 'text');
        $t->setPrimaryKey(['name']);

        $t = $schema->createTable('jobs');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('attempts', 'integer');
        $t->addColumn('error_code', 'string', ['length' => 100,'notnull' => false]);
        $t->addColumn('error_params', 'json');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('type', 'string', ['length' => 50]);
        $t->addColumn('project_id', 'string', ['length' => 26,'notnull' => false]);
        $t->addColumn('payload', 'json');
        $t->addColumn('actor', 'string', ['length' => 255]);
        $t->addColumn('target', 'string', ['length' => 255]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['project_id']);

        $t = $schema->createTable('domains');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('certificate', 'string', ['length' => 20]);
        $t->addColumn('hostname', 'string', ['length' => 253]);
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->addColumn('site_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['hostname']);
        $t->addIndex(['project_id']);
        $t->addIndex(['site_id']);

        $t = $schema->createTable('deployments');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('revision', 'string', ['length' => 100,'notnull' => false]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('snapshot_id', 'string', ['length' => 26,'notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('git_ref', 'string', ['length' => 255,'notnull' => false]);
        $t->addColumn('site_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['site_id']);

        $t = $schema->createTable('projects');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 60]);
        $t->addColumn('slug', 'string', ['length' => 41]);
        $t->addColumn('isolation', 'string', ['length' => 20]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['slug']);

        $t = $schema->createTable('memberships');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('role', 'string', ['length' => 20]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('project_id', 'string', ['length' => 26,'notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['user_id', 'project_id']);
        $t->addIndex(['user_id']);
        $t->addIndex(['project_id']);

        $t = $schema->createTable('sites');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('current_deployment_id', 'string', ['length' => 26,'notnull' => false]);
        $t->addColumn('name', 'string', ['length' => 100]);
        $t->addColumn('runtime', 'string', ['length' => 20]);
        $t->addColumn('git_url', 'string', ['length' => 255,'notnull' => false]);
        $t->addColumn('branch', 'string', ['length' => 100,'notnull' => false]);
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['project_id']);

        $t = $schema->createTable('notification_reads');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('read_at', 'datetime_immutable');
        $t->addColumn('notification_id', 'string', ['length' => 26]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['notification_id', 'user_id']);

        $t = $schema->createTable('audit_entries');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('at', 'datetime_immutable');
        $t->addColumn('actor', 'string', ['length' => 255]);
        $t->addColumn('action', 'string', ['length' => 100]);
        $t->addColumn('target', 'string', ['length' => 255]);
        $t->addColumn('params', 'json');
        $t->setPrimaryKey(['id']);

        $t = $schema->createTable('messenger_messages');
        $t->addColumn('id', 'bigint', ['autoincrement' => true]);
        $t->addColumn('body', 'text');
        $t->addColumn('headers', 'text');
        $t->addColumn('queue_name', 'string', ['length' => 190]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('available_at', 'datetime_immutable');
        $t->addColumn('delivered_at', 'datetime_immutable', ['notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['queue_name', 'available_at', 'delivered_at', 'id']);

        $schema->getTable('api_tokens')->addForeignKeyConstraint('users', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('snapshots')->addForeignKeyConstraint('projects', ['project_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('domains')->addForeignKeyConstraint('projects', ['project_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('domains')->addForeignKeyConstraint('sites', ['site_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('deployments')->addForeignKeyConstraint('sites', ['site_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('memberships')->addForeignKeyConstraint('users', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('memberships')->addForeignKeyConstraint('projects', ['project_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('sites')->addForeignKeyConstraint('projects', ['project_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('messenger_messages');
        $schema->dropTable('audit_entries');
        $schema->dropTable('notification_reads');
        $schema->dropTable('sites');
        $schema->dropTable('memberships');
        $schema->dropTable('projects');
        $schema->dropTable('deployments');
        $schema->dropTable('domains');
        $schema->dropTable('jobs');
        $schema->dropTable('system_settings');
        $schema->dropTable('notifications');
        $schema->dropTable('snapshots');
        $schema->dropTable('api_tokens');
        $schema->dropTable('users');
    }
}
