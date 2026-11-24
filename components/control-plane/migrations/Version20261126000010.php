<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Phase 4 (metrics): local time series store with retention tiers and the open live streams. */
final class Version20261126000010 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Metrics: metric_points, metric_live_connections';
    }

    public function up(Schema $schema): void
    {
        $t = $schema->createTable('metric_points');
        $t->addColumn('scope', 'string', ['length' => 16]);
        $t->addColumn('target', 'string', ['length' => 40]);
        $t->addColumn('metric', 'string', ['length' => 16]);
        $t->addColumn('tier', 'smallint');
        $t->addColumn('ts', 'integer');
        $t->addColumn('value', 'float');
        $t->addColumn('peak', 'float', ['notnull' => false]);
        $t->setPrimaryKey(['scope', 'target', 'metric', 'tier', 'ts']);
        $t = $schema->createTable('metric_live_connections');
        $t->addColumn('id', 'string', ['length' => 26]);
        $t->addColumn('user_id', 'string', ['length' => 26]);
        $t->addColumn('touched_at', 'integer');
        $t->setPrimaryKey(['id']);
        $t->addIndex(['user_id'], 'IDX_DDAEE4F5A76ED395');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('metric_live_connections');
        $schema->dropTable('metric_points');
    }
}
