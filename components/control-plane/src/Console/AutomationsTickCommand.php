<?php

declare(strict_types=1);

namespace App\Console;

use App\Automation\Scheduler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:automations:tick', 'Start scheduled automations, continue delayed runs, expire approvals that ran out (run every 30 s)')]
final readonly class AutomationsTickCommand
{
    public function __construct(private Scheduler $scheduler, private \App\Module\Modules $modules)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->modules->enabled(\App\Module\Modules::INTEGRATIONS)) {
            $io->writeln('Module switched off, nothing to do.'); // HP-10: a disabled module runs no background work

            return 0;
        }
        $r = $this->scheduler->tick();
        $io->writeln("{$r['started']} scheduled run(s) started, {$r['resumed']} resumed, {$r['expired']} approval(s) expired.");

        return 0;
    }
}
