<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Chat tabs of the assistant: private to one user, 30 days (ADR-0009 addendum). */
final class Version20261230000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'assistant_conversations';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('assistant_conversations');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('title', 'string', ['length' => 60, 'notnull' => false]);
        $t->addColumn('turns', 'json');
        $t->addColumn('created_at', 'datetime_immutable');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['user_id', 'updated_at']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('assistant_conversations');
    }
}
