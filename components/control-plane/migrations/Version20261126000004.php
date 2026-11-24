<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Hosting: mail (servers, domains, mailboxes, aliases, app passwords). Written against the Schema API (PostgreSQL and SQLite). */
final class Version20261126000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hosting: mail (servers, domains, mailboxes, aliases, app passwords).';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('mail_servers');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('diagnosis', 'json', ['notnull' => false]);
        $t->addColumn('replication', 'json');
        $t->addColumn('ptr', 'json');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 80]);
        $t->addColumn('type', 'string', ['length' => 20]);
        $t->addColumn('node_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('hostname', 'string', ['length' => 253]);
        $t->addColumn('relay', 'json');
        $t->addColumn('send_limit_per_hour', 'integer');
        $t->addColumn('managed_mailboxes', 'boolean');
        $t->addColumn('is_default', 'boolean');
        $t->setPrimaryKey(['id']);
        $t = $schema->createTable('mail_domains');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('diagnosis', 'json', ['notnull' => false]);
        $t->addColumn('dns_managed', 'boolean');
        $t->addColumn('required_dns_records', 'json');
        $t->addColumn('dkim', 'json');
        $t->addColumn('dmarc_policy', 'string', ['length' => 12]);
        $t->addColumn('catch_all', 'string', ['length' => 255, 'notnull' => false]);
        $t->addColumn('max_mailboxes', 'integer', ['notnull' => false]);
        $t->addColumn('default_quota_mb', 'integer');
        $t->addColumn('send_limit_per_hour', 'integer', ['notnull' => false]);
        $t->addColumn('allow_external_forwarding', 'boolean');
        $t->addColumn('spam', 'json');
        $t->addColumn('deliverability', 'json');
        $t->addColumn('purge_after', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('last_check_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('domain', 'string', ['length' => 253]);
        $t->addColumn('standby_server_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('subscription_id', 'string', ['length' => 26]);
        $t->addColumn('server_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['domain'], 'UNIQ_56C63EF2A7A91E0B');
        $t->addIndex(['subscription_id'], 'IDX_56C63EF29A1887DC');
        $t->addIndex(['standby_server_id'], 'IDX_56C63EF2700BDE83');
        $t->addIndex(['server_id'], 'IDX_56C63EF21844E6B7');
        $t = $schema->createTable('mailboxes');
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('used_mb', 'integer');
        $t->addColumn('password_hash', 'text', ['notnull' => false]);
        $t->addColumn('must_change_password', 'boolean');
        $t->addColumn('last_login_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('purge_after', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('autoresponder', 'json');
        $t->addColumn('forward', 'json');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('local_part', 'string', ['length' => 64]);
        $t->addColumn('display_name', 'string', ['length' => 80, 'notnull' => false]);
        $t->addColumn('quota_mb', 'integer');
        $t->addColumn('send_limit_per_hour', 'integer', ['notnull' => false]);
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('domain_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['domain_id', 'local_part'], 'UNIQ_3DAF519B115F0EE575101A15');
        $t->addIndex(['domain_id'], 'IDX_3DAF519B115F0EE5');
        $t = $schema->createTable('mail_aliases');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('source', 'string', ['length' => 64]);
        $t->addColumn('destinations', 'json');
        $t->addColumn('keep_copy', 'boolean');
        $t->addColumn('enabled', 'boolean');
        $t->addColumn('domain_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['domain_id', 'source'], 'UNIQ_85AF3A56115F0EE55F8A7F73');
        $t->addIndex(['domain_id'], 'IDX_85AF3A56115F0EE5');
        $t = $schema->createTable('mail_app_passwords');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('last_used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('name', 'string', ['length' => 60]);
        $t->addColumn('prefix', 'string', ['length' => 12]);
        $t->addColumn('hash', 'text');
        $t->addColumn('mailbox_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['mailbox_id'], 'IDX_5FCF762F66EC35CC');
        $schema->getTable('mail_domains')->addForeignKeyConstraint('mail_servers', ['standby_server_id'], ['id'], ['onDelete' => 'SET NULL']);
        $schema->getTable('mail_domains')->addForeignKeyConstraint('subscriptions', ['subscription_id'], ['id']);
        $schema->getTable('mail_domains')->addForeignKeyConstraint('mail_servers', ['server_id'], ['id']);
        $schema->getTable('mailboxes')->addForeignKeyConstraint('mail_domains', ['domain_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('mail_aliases')->addForeignKeyConstraint('mail_domains', ['domain_id'], ['id'], ['onDelete' => 'CASCADE']);
        $schema->getTable('mail_app_passwords')->addForeignKeyConstraint('mailboxes', ['mailbox_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('mail_app_passwords');
        $schema->dropTable('mail_aliases');
        $schema->dropTable('mailboxes');
        $schema->dropTable('mail_domains');
        $schema->dropTable('mail_servers');
    }
}
