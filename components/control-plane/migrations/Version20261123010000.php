<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind API tokens to the password they were issued for';
    }

    public function up(Schema $schema): void
    {
        // Existing tokens cannot be stamped: drop them, users sign in again once.
        $this->addSql('DELETE FROM api_tokens');
        $schema->getTable('api_tokens')->addColumn('password_stamp', 'string', ['length' => 64]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('api_tokens')->dropColumn('password_stamp');
    }
}
