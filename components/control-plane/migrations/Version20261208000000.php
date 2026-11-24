<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Prüfpunkt 1 (B-11): `jobs.nexusd_actor`, the actor a job of an acting support session shows to nexusd (`support:<id>;obo=<id>`). */
final class Version20261208000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'jobs.nexusd_actor';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('jobs')->addColumn('nexusd_actor', 'string', ['length' => 128, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('jobs')->dropColumn('nexusd_actor');
    }
}
