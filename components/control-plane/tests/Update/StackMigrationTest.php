<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Tests\ApiTestCase;
use DoctrineMigrations\Version20270102000100;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 2).'/migrations/Version20270102000100.php';

/** An update must never break on the stack tables (ADR-0030): the migration only adds, and running it on a database that has them changes nothing. */
final class StackMigrationTest extends ApiTestCase
{
    public function testTheMigrationAddsWhatIsMissingAndChangesNothingWhereItIsThere(): void
    {
        $connection = $this->em->getConnection();
        $manager = $connection->createSchemaManager();
        $present = $manager->introspectSchema();
        $migration = new Version20270102000100($connection, new NullLogger());

        $after = $manager->introspectSchema();
        $migration->up($after);
        self::assertTrue($manager->createComparator()->compareSchemas($present, $after)->isEmpty(), 'nothing to add where the tables and the column are there');

        // an installation from before this version: no stack tables, no column
        $old = $manager->introspectSchema();
        foreach (['stack_variables', 'stack_revisions', 'stacks'] as $table) {
            $old->dropTable($table);
        }
        $old->getTable('domains')->dropColumn('stack_id');
        $migrated = clone $old;
        $migration->up($migrated);
        self::assertSame(['stack_revisions', 'stack_variables', 'stacks'], array_values(array_intersect(['stack_revisions', 'stack_variables', 'stacks'], array_map(static fn ($t): string => $t->getName(), $migrated->getTables()))) ?: [], 'the tables come back');
        self::assertTrue($migrated->getTable('domains')->hasColumn('stack_id'));
        $again = clone $migrated;
        $migration->up($again);
        self::assertTrue($manager->createComparator()->compareSchemas($migrated, $again)->isEmpty(), 'a second run is a no-op');
        // and it is the same shape the entities describe
        self::assertTrue($manager->createComparator()->compareSchemas($present, $migrated)->isEmpty(), json_encode(array_map(static fn ($t) => $t->getName(), $manager->createComparator()->compareSchemas($present, $migrated)->getAlteredTables())));
    }
}
