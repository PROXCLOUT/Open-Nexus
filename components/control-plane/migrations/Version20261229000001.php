<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A website or database created with a store template's stack points at the template service (ADR-0018, stack addendum). */
final class Version20261229000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'services.stack_parent_id';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('services')->addColumn('stack_parent_id', 'string', ['length' => 26, 'notnull' => false]);
    }

    public function postUp(Schema $schema): void
    {
        // installs made before this column: take the link from the template service (`spec.stack.createdIds`)
        foreach ($this->connection->fetchAllAssociative("SELECT id, spec FROM services WHERE kind = 'catalog'") as $row) {
            $stack = (json_decode((string) $row['spec'], true) ?: [])['stack'] ?? null;
            foreach (is_array($stack) ? (array) ($stack['createdIds'] ?? []) : [] as $id) {
                $id === $row['id'] || $this->connection->executeStatement('UPDATE services SET stack_parent_id = ? WHERE id = ?', [$row['id'], $id]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('services')->dropColumn('stack_parent_id');
    }
}
