<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Public addresses of a server (node): IPv4, IPv6 and host name, needed for mail and DNS (web goes through the tunnel). */
final class Version20261218000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'nodes.public_ipv4, nodes.public_ipv6, nodes.public_hostname';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->getTable('nodes');
        $t->addColumn('public_ipv4', 'string', ['length' => 15, 'notnull' => false]);
        $t->addColumn('public_ipv6', 'string', ['length' => 45, 'notnull' => false]);
        $t->addColumn('public_hostname', 'string', ['length' => 253, 'notnull' => false]);
    }
}
