<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** SFTP with password (`ssh_users`), domain rename and the link of a domain to its DNS zone (`domains`). */
final class Version20261128000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ssh_users: password_auth, password_hash, password_set_at; domains: dns_zone_id, previous_hostnames, pending_rename';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->getTable('ssh_users');
        $t->addColumn('password_auth', 'boolean', ['default' => false]);
        $t->addColumn('password_hash', 'string', ['length' => 255, 'notnull' => false]);
        $t->addColumn('password_set_at', 'datetime_immutable', ['notnull' => false]);

        $t = $schema->getTable('domains');
        $t->addColumn('dns_zone_id', 'string', ['length' => 26, 'notnull' => false]);
        $t->addColumn('previous_hostnames', 'json', ['default' => '[]']);
        $t->addColumn('pending_rename', 'json', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $t = $schema->getTable('ssh_users');
        $t->dropColumn('password_auth');
        $t->dropColumn('password_hash');
        $t->dropColumn('password_set_at');
        $t = $schema->getTable('domains');
        $t->dropColumn('dns_zone_id');
        $t->dropColumn('previous_hostnames');
        $t->dropColumn('pending_rename');
    }
}
