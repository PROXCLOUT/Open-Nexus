<?php

declare(strict_types=1);

namespace App\Monitoring\Command;

use App\Monitoring\MonitorRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:monitors:run', 'Run the monitors that are due from the control plane (builtin location), prune old results, report silent agents (every 30 s)')]
final readonly class MonitorsRunCommand
{
    public function __construct(private MonitorRunner $runner, private \App\Module\Modules $modules)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->modules->enabled(\App\Module\Modules::MONITORING)) {
            $io->writeln('Module switched off, nothing to do.'); // HP-10: a disabled module runs no background work

            return 0;
        }
        $r = $this->runner->run();
        $io->writeln(sprintf('%d monitor(s) checked, %d managed created, %d result(s) pruned, %d silent location(s).', $r['checked'], $r['managed'], $r['pruned'], $r['silent']));

        return 0;
    }
}
