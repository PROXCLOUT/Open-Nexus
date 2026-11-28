<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Step-by-step log of a job (test run of a store template, installs and updates): bounded JSON, kept with the job. */
final class Version20261226000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'jobs.log';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('jobs')->addColumn('log', 'json', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('jobs')->dropColumn('log');
    }
}
