<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ADR-0029 phase 2 (MN-22): join file with address and attempt counter, candidate key set and fingerprint of a worker. */
final class Version20261231000500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'nodes: fingerprint, candidate_keys; join_tokens: address, attempts';
    }

    public function up(Schema $schema): void
    {
        $nodes = $schema->getTable('nodes');
        $nodes->addColumn('fingerprint', 'string', ['length' => 64, 'notnull' => false]);
        $nodes->addColumn('candidate_keys', 'json', ['notnull' => false]);
        $tokens = $schema->getTable('join_tokens');
        $tokens->addColumn('attempts', 'integer', ['default' => 0]);
        $tokens->addColumn('address', 'string', ['length' => 60, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $nodes = $schema->getTable('nodes');
        $nodes->dropColumn('fingerprint');
        $nodes->dropColumn('candidate_keys');
        $tokens = $schema->getTable('join_tokens');
        $tokens->dropColumn('attempts');
        $tokens->dropColumn('address');
    }
}
