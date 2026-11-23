<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Help requests; ownership verification for domains';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('help_requests');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('status', 'string', ['length' => 20]);
        $t->addColumn('reply', 'text', ['notnull' => false]);
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->addColumn('site_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('created_by', 'string', ['length' => 255]);
        $t->addColumn('subject', 'string', ['length' => 120]);
        $t->addColumn('message', 'text');
        $t->addColumn('context', 'json');
        $t->addColumn('project_id', 'string', ['length' => 26]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['project_id']);
        $t->addForeignKeyConstraint('projects', ['project_id'], ['id'], ['onDelete' => 'CASCADE']);

        // Domains that exist already are routed today: they count as verified.
        $d = $schema->getTable('domains');
        $d->addColumn('verification_status', 'string', ['length' => 20, 'default' => 'verified']);
        $d->addColumn('verification_token', 'string', ['length' => 64, 'notnull' => false]);
        $d->addColumn('verification_checked_at', 'datetime_immutable', ['notnull' => false]);
        $d->addColumn('verification_started_at', 'datetime_immutable', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('help_requests');
        $d = $schema->getTable('domains');
        foreach (['verification_status', 'verification_token', 'verification_checked_at', 'verification_started_at'] as $column) {
            $d->dropColumn($column);
        }
    }
}
