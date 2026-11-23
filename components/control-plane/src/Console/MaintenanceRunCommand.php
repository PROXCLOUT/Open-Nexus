<?php

declare(strict_types=1);

namespace App\Console;

use App\Update\MaintenanceRunner;
use App\Update\UpdateChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:maintenance:run', 'Apply pending security updates inside the maintenance window (run every few minutes)')]
final readonly class MaintenanceRunCommand
{
    public function __construct(private UpdateChecker $updates, private MaintenanceRunner $runner)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->updates->check(); // idempotent: notifies once per version
        $io->writeln('maintenance='.$this->runner->run());

        return 0;
    }
}
