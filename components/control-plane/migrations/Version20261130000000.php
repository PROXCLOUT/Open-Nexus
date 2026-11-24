<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lokale Store-Einträge: `kind` template oder extension (Standard extension). */
final class Version20261130000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'store_items.kind (template|extension, default extension)';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->getTable('store_items');
        $t->addColumn('kind', 'string', ['length' => 20, 'notnull' => true, 'default' => 'extension']);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('store_items')->dropColumn('kind');
    }
}