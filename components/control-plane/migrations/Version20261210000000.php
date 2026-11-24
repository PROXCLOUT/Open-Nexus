<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** KI and assistant (ADR-0009, Q12): `ai_providers`, `ai_models`, `ai_assignments`, `ai_keys`, `ai_usage`. */
final class Version20261210000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ai_providers, ai_models, ai_assignments, ai_keys, ai_usage';
    }

    public function up(Schema $schema): void
    {
        $p = $schema->createTable('ai_providers');
        $p->addColumn('id', 'string', ['length' => 26]);
        $p->addColumn('status', 'string', ['length' => 20]);
        $p->addColumn('last_checked_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('last_error', 'string', ['length' => 60, 'notnull' => false]);
        $p->addColumn('created_at', 'datetime_immutable');
        $p->addColumn('type', 'string', ['length' => 20]);
        $p->addColumn('name', 'string', ['length' => 60]);
        $p->addColumn('base_url', 'string', ['length' => 2048, 'notnull' => false]);
        $p->addColumn('location', 'string', ['length' => 10]);
        $p->addColumn('enabled', 'boolean');
        $p->addColumn('api_key', 'text', ['notnull' => false]);
        $p->setPrimaryKey(['id']);
        $p->addUniqueIndex(['name']);

        $m = $schema->createTable('ai_models');
        $m->addColumn('id', 'string', ['length' => 26]);
        $m->addColumn('created_at', 'datetime_immutable');
        $m->addColumn('provider_id', 'string', ['length' => 26]);
        $m->addColumn('model_id', 'string', ['length' => 200]);
        $m->addColumn('slug', 'string', ['length' => 64]);
        $m->addColumn('display_name', 'string', ['length' => 80]);
        $m->addColumn('capabilities', 'json');
        $m->addColumn('enabled', 'boolean');
        $m->addColumn('price_in_per_mtok', 'float', ['notnull' => false]);
        $m->addColumn('price_out_per_mtok', 'float', ['notnull' => false]);
        $m->setPrimaryKey(['id']);
        $m->addUniqueIndex(['slug']);
        $m->addIndex(['provider_id']);
        $m->addForeignKeyConstraint('ai_providers', ['provider_id'], ['id'], ['onDelete' => 'CASCADE']);

        $a = $schema->createTable('ai_assignments');
        $a->addColumn('id', 'string', ['length' => 26]);
        $a->addColumn('consent', 'json', ['notnull' => false]);
        $a->addColumn('created_at', 'datetime_immutable');
        $a->addColumn('updated_at', 'datetime_immutable');
        $a->addColumn('customer_id', 'string', ['length' => 26]);
        $a->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $a->addColumn('model_ids', 'json');
        $a->addColumn('default_model_id', 'string', ['length' => 26]);
        $a->addColumn('monthly_token_quota', 'integer', ['notnull' => false]);
        $a->addColumn('purposes', 'json');
        $a->setPrimaryKey(['id']);
        $a->addIndex(['customer_id', 'subscription_id']);

        $k = $schema->createTable('ai_keys');
        $k->addColumn('id', 'string', ['length' => 26]);
        $k->addColumn('status', 'string', ['length' => 10]);
        $k->addColumn('created_at', 'datetime_immutable');
        $k->addColumn('last_used_at', 'datetime_immutable', ['notnull' => false]);
        $k->addColumn('customer_id', 'string', ['length' => 26]);
        $k->addColumn('subscription_id', 'string', ['length' => 26]);
        $k->addColumn('name', 'string', ['length' => 80]);
        $k->addColumn('prefix', 'string', ['length' => 12]);
        $k->addColumn('key_hash', 'string', ['length' => 64]);
        $k->addColumn('created_by', 'string', ['length' => 180]);
        $k->addColumn('expires_at', 'datetime_immutable', ['notnull' => false]);
        $k->setPrimaryKey(['id']);
        $k->addUniqueIndex(['key_hash']);
        $k->addIndex(['subscription_id']);

        $u = $schema->createTable('ai_usage');
        $u->addColumn('id', 'string', ['length' => 26]);
        $u->addColumn('requests', 'bigint');
        $u->addColumn('tokens_in', 'bigint');
        $u->addColumn('tokens_out', 'bigint');
        $u->addColumn('cost_micro', 'bigint');
        $u->addColumn('period', 'string', ['length' => 7]);
        $u->addColumn('customer_id', 'string', ['length' => 26]);
        $u->addColumn('subscription_id', 'string', ['length' => 26]);
        $u->addColumn('model_id', 'string', ['length' => 26]);
        $u->addColumn('purpose', 'string', ['length' => 20]);
        $u->setPrimaryKey(['id']);
        $u->addUniqueIndex(['period', 'customer_id', 'subscription_id', 'model_id', 'purpose']);
    }

    public function down(Schema $schema): void
    {
        foreach (['ai_usage', 'ai_keys', 'ai_assignments', 'ai_models', 'ai_providers'] as $table) {
            $schema->dropTable($table);
        }
    }
}
