<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Mail UI, spam filter, webmail (ADR-0020): `mail_webmail_sessions`, `mailboxes.forward_keep_copy`. */
final class Version20261204000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'mail_webmail_sessions; mailboxes: forward_keep_copy';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('mail_webmail_sessions');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('mailbox_id', 'string', ['length' => 26]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('token_hash', 'string', ['length' => 64]);
        $t->addColumn('expires_at', 'datetime_immutable');
        $t->addColumn('used_at', 'datetime_immutable', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['token_hash']);
        $t->addIndex(['mailbox_id']);
        $t->addForeignKeyConstraint('mailboxes', ['mailbox_id'], ['id'], ['onDelete' => 'CASCADE']);

        $schema->getTable('mailboxes')->addColumn('forward_keep_copy', 'boolean', ['default' => true]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('mailboxes')->dropColumn('forward_keep_copy');
        $schema->dropTable('mail_webmail_sessions');
    }
}
