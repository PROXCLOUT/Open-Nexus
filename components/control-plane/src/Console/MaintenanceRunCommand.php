<?php

declare(strict_types=1);

namespace App\Console;

use App\SecurityOps\Malware\MalwareMaintenance;
use App\Hosting\Php\PhpMaintenance;
use App\Update\MaintenanceRunner;
use App\Update\UpdateChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:maintenance:run', 'Apply pending security updates inside the maintenance window (run every few minutes)')]
final readonly class MaintenanceRunCommand
{
    public function __construct(private UpdateChecker $updates, private MaintenanceRunner $runner, private PhpMaintenance $php, private MalwareMaintenance $malware)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->updates->check(); // idempotent: notifies once per version
        $io->writeln('maintenance='.$this->runner->run());
        $alerts = $this->php->alert(); // vulnerable or unsupported PHP versions: once per service and patch level
        $io->writeln('php_vulnerable='.$alerts['vulnerable'].' php_eol='.$alerts['eol'].' php_auto_patch='.$this->php->autoPatch());

        foreach ($this->malware->run() as $what => $count) {
            $io->writeln('malware.'.$what.'='.$count);
        }

        return 0;
    }
}
