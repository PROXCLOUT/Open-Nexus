<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Terminal sessions know their target (`cell` or `service`: the instance of an image service, ADR-0028): `TerminalSession.target` is required in the API. */
final class Version20261231000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'terminal_sessions.target';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('terminal_sessions')->addColumn('target', 'string', ['length' => 7, 'default' => 'cell']);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('terminal_sessions')->dropColumn('target');
    }
}
