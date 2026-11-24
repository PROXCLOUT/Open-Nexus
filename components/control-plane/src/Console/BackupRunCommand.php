<?php

declare(strict_types=1);

namespace App\Console;

use App\Backup\BackupScheduler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:backup:run', 'Start the backup policies and the restore tests that are due (run every minute)')]
final readonly class BackupRunCommand
{
    public function __construct(private BackupScheduler $scheduler)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        foreach ($this->scheduler->run() as $what => $count) {
            $io->writeln(sprintf('%-14s %d', $what, $count));
        }

        return 0;
    }
}
