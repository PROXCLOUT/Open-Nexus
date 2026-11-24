<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** WAF and intrusion prevention (ADR-0016): `waf_sites`, `waf_exclusions`, `waf_custom_rules`, `waf_events`, `ips_decisions`. */
final class Version20261203000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'waf_sites, waf_exclusions, waf_custom_rules, waf_events, ips_decisions';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('waf_sites');
        $t->addColumn('domain_id', 'string', ['length' => 26]);
        $t->addColumn('mode', 'string', ['length' => 10]);
        $t->addColumn('paranoia', 'integer');
        $t->addColumn('crs_version', 'string', ['length' => 20]);
        $t->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $t->setPrimaryKey(['domain_id']);

        $t = $schema->createTable('waf_exclusions');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('domain_id', 'string', ['length' => 26]);
        $t->addColumn('customer', 'string', ['length' => 26]);
        $t->addColumn('subscription', 'string', ['length' => 26]);
        $t->addColumn('project', 'string', ['length' => 26]);
        $t->addColumn('rule_id', 'integer', ['notnull' => false]);
        $t->addColumn('range_from', 'integer', ['notnull' => false]);
        $t->addColumn('range_to', 'integer', ['notnull' => false]);
        $t->addColumn('rule_tag', 'string', ['length' => 64, 'notnull' => false]);
        $t->addColumn('path_prefix', 'string', ['length' => 256, 'notnull' => false]);
        $t->addColumn('variable', 'string', ['length' => 20, 'notnull' => false]);
        $t->addColumn('name', 'string', ['length' => 64, 'notnull' => false]);
        $t->addColumn('reason', 'text');
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('created_by', 'string', ['length' => 100]);
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['domain_id']);

        $t = $schema->createTable('waf_custom_rules');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('sec_lang', 'text');
        $t->addColumn('scope_type', 'string', ['length' => 10]);
        $t->addColumn('domain_ids', 'json');
        $t->addColumn('mode', 'string', ['length' => 10]);
        $t->addColumn('created_by', 'string', ['length' => 100]);
        $t->addColumn('expires_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('status', 'string', ['length' => 12]);
        $t->addColumn('validation', 'json', ['notnull' => false]);
        $t->addColumn('validated_hash', 'string', ['length' => 64, 'notnull' => false]);
        $t->addColumn('active_sec_lang', 'text', ['notnull' => false]);
        $t->addColumn('active_version', 'integer', ['notnull' => false]);
        $t->addColumn('draft_version', 'integer', ['notnull' => false]);
        $t->addColumn('version', 'integer');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $t->setPrimaryKey(['id']);

        $t = $schema->createTable('waf_events');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('ts', 'integer');
        $t->addColumn('domain_id', 'string', ['length' => 26]);
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->addColumn('subscription_id', 'string', ['length' => 26]);
        $t->addColumn('customer_id', 'string', ['length' => 26]);
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->addColumn('rule_id', 'integer');
        $t->addColumn('message_key', 'string', ['length' => 80]);
        $t->addColumn('severity', 'string', ['length' => 10]);
        $t->addColumn('category', 'string', ['length' => 20]);
        $t->addColumn('action', 'string', ['length' => 24]);
        $t->addColumn('uri', 'string', ['length' => 256]);
        $t->addColumn('method', 'string', ['length' => 10]);
        $t->addColumn('status', 'integer', ['notnull' => false]);
        $t->addColumn('ip', 'string', ['length' => 45]);
        $t->addColumn('country', 'string', ['length' => 2, 'notnull' => false]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['ts']);
        $t->addIndex(['domain_id', 'ts']);
        $t->addIndex(['subscription_id', 'ts']);

        $t = $schema->createTable('ips_decisions');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('target', 'string', ['length' => 64]);
        $t->addColumn('origin', 'string', ['length' => 12]);
        $t->addColumn('scenario', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('reason', 'string', ['length' => 200, 'notnull' => false]);
        $t->addColumn('node_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('country', 'string', ['length' => 2, 'notnull' => false]);
        $t->addColumn('asn', 'integer', ['notnull' => false]);
        $t->addColumn('created_by', 'string', ['length' => 100, 'notnull' => false]);
        $t->addColumn('active', 'boolean');
        $t->addColumn('node_decisions', 'json');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['active', 'expires_at']);
        $t->addIndex(['created_at']);
    }

    public function down(Schema $schema): void
    {
        foreach (['ips_decisions', 'waf_events', 'waf_custom_rules', 'waf_exclusions', 'waf_sites'] as $table) {
            $schema->dropTable($table);
        }
    }
}
