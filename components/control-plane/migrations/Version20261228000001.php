<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Variables shared by all services of an environment (Umgebung › Variablen). */
final class Version20261228000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'environment_vars';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('environment_vars');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('environment_id', 'string', ['length' => 26]);
        $t->addColumn('name', 'string', ['length' => 128]);
        $t->addColumn('value', 'text');
        $t->addColumn('secret', 'boolean');
        $t->addColumn('missing', 'boolean');
        $t->addColumn('updated_at', 'datetime_immutable');
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['environment_id', 'name']);
        $t->addForeignKeyConstraint('environments', ['environment_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('environment_vars');
    }
}
