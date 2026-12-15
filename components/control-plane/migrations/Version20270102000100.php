<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ADR-0030 phase 2: own Compose stacks of the operator (`stacks`, `stack_revisions`, `stack_variables`) and the route of a domain to a stack
 * (`domains.stack_id`). Additive and safe to run again: every table and column is only created when it is missing; nothing existing is changed,
 * and the module `stacks` is off by default, so an update changes nothing for an installation that does not use it.
 */
final class Version20270102000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'stacks, stack_revisions, stack_variables, domains.stack_id (ADR-0030, additive)';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('stacks')) {
            $t = $schema->createTable('stacks');
            $t->addColumn('id', 'string', ['length' => 26]);
            $t->addColumn('environment_id', 'string', ['length' => 26]);
            $t->addColumn('name', 'string', ['length' => 41]);
            $t->addColumn('repo', 'string', ['length' => 255]);
            $t->addColumn('ref', 'string', ['length' => 255]);
            $t->addColumn('status', 'string', ['length' => 20]);
            $t->addColumn('config', 'json');
            $t->addColumn('key_public', 'text', ['notnull' => false]);
            $t->addColumn('key_fingerprint', 'string', ['length' => 80, 'notnull' => false]);
            $t->addColumn('inspected', 'json', ['notnull' => false]);
            $t->addColumn('current_revision_id', 'string', ['length' => 26, 'notnull' => false]);
            $t->addColumn('env_dirty', 'boolean');
            $t->addColumn('variables_version', 'integer');
            $t->addColumn('diagnosis', 'json', ['notnull' => false]);
            $t->addColumn('created_at', 'datetime_immutable');
            $t->setPrimaryKey(['id']);
            $t->addIndex(['environment_id']);
            $t->addUniqueIndex(['environment_id', 'name']);
            $t->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);
        }
        if (!$schema->hasTable('stack_revisions')) {
            $t = $schema->createTable('stack_revisions');
            $t->addColumn('id', 'string', ['length' => 26]);
            $t->addColumn('stack_id', 'string', ['length' => 26]);
            $t->addColumn('revision_number', 'integer');
            $t->addColumn('commit_sha', 'string', ['length' => 40]);
            $t->addColumn('compose_sha256', 'string', ['length' => 64]);
            $t->addColumn('config', 'json');
            $t->addColumn('trigger_kind', 'string', ['length' => 12]);
            $t->addColumn('actor', 'string', ['length' => 255]);
            $t->addColumn('variables_version', 'integer');
            $t->addColumn('status', 'string', ['length' => 20]);
            $t->addColumn('error', 'json', ['notnull' => false]);
            $t->addColumn('services', 'json');
            $t->addColumn('job_id', 'string', ['length' => 26, 'notnull' => false]);
            $t->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
            $t->addColumn('created_at', 'datetime_immutable');
            $t->setPrimaryKey(['id']);
            $t->addIndex(['stack_id', 'revision_number']);
            $t->addForeignKeyConstraint('stacks', ['stack_id'], ['id'], ['onDelete' => 'CASCADE']);
        }
        if (!$schema->hasTable('stack_variables')) {
            $t = $schema->createTable('stack_variables');
            $t->addColumn('id', 'string', ['length' => 26]);
            $t->addColumn('stack_id', 'string', ['length' => 26]);
            $t->addColumn('service', 'string', ['length' => 31]);
            $t->addColumn('name', 'string', ['length' => 64]);
            $t->addColumn('var_value', 'text');
            $t->addColumn('secret', 'boolean');
            $t->addColumn('updated_at', 'datetime_immutable');
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['stack_id', 'service', 'name']);
            $t->addForeignKeyConstraint('stacks', ['stack_id'], ['id'], ['onDelete' => 'CASCADE']);
        }
        $domains = $schema->getTable('domains');
        if (!$domains->hasColumn('stack_id')) {
            $domains->addColumn('stack_id', 'string', ['length' => 26, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->hasTable('stack_variables') && $schema->dropTable('stack_variables');
        $schema->hasTable('stack_revisions') && $schema->dropTable('stack_revisions');
        $schema->hasTable('stacks') && $schema->dropTable('stacks');
        $schema->getTable('domains')->hasColumn('stack_id') && $schema->getTable('domains')->dropColumn('stack_id');
    }
}
