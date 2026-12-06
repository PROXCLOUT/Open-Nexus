<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ADR-0029: WireGuard is gone; nodes no longer carry a WireGuard key or address. There are no productive workers, so nothing to migrate. */
final class Version20261231000400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'nodes: drop wireguard_public_key and wireguard_address';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->getTable('nodes');
        $t->dropIndex('UNIQ_1D3D05FC7E73FD27');
        $t->dropColumn('wireguard_public_key');
        $t->dropColumn('wireguard_address');
    }

    public function down(Schema $schema): void
    {
        $t = $schema->getTable('nodes');
        $t->addColumn('wireguard_public_key', 'text', ['notnull' => false]);
        $t->addColumn('wireguard_address', 'string', ['length' => 45, 'notnull' => false]);
        $t->addUniqueIndex(['wireguard_address'], 'UNIQ_1D3D05FC7E73FD27');
    }
}
