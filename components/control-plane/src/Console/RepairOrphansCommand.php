<?php

declare(strict_types=1);

namespace App\Console;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:repair:orphans', 'Remove rows that point to a deleted service (SQLite does not enforce ON DELETE CASCADE); idempotent, --dry-run only counts')]
final readonly class RepairOrphansCommand
{
    /** table => column; ON DELETE CASCADE rows are deleted, SET NULL rows are cleared */
    private const CASCADE = ['database_admin_sessions' => 'service_id', 'deployments' => 'service_id', 'env_vars' => 'service_id', 'project_packages' => 'service_id'];
    private const SET_NULL = ['domains' => 'service_id'];

    public function __construct(private Connection $db)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Only count, change nothing')] bool $dryRun = false): int
    {
        $total = 0;
        foreach (self::CASCADE + self::SET_NULL as $table => $column) {
            $where = "{$column} IS NOT NULL AND {$column} NOT IN (SELECT id FROM services)";
            $count = (int) $this->db->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$where}");
            if ($count > 0 && !$dryRun) {
                isset(self::CASCADE[$table])
                    ? $this->db->executeStatement("DELETE FROM {$table} WHERE {$where}")
                    : $this->db->executeStatement("UPDATE {$table} SET {$column} = NULL WHERE {$where}");
            }
            $io->writeln("{$table}={$count}");
            $total += $count;
        }
        $io->success($dryRun ? "{$total} orphaned row(s) found." : "{$total} orphaned row(s) repaired.");

        return 0;
    }
}
