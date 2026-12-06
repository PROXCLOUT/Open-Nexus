<?php

declare(strict_types=1);

namespace App\Monitoring\Command;

use App\Monitoring\AlertEvaluator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:alerts:evaluate', 'Evaluate the alert rules (metrics, events, monitors): fire, repeat, resolve (every 30 s)')]
final readonly class AlertsEvaluateCommand
{
    public function __construct(private AlertEvaluator $evaluator, private \App\Module\Modules $modules)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->modules->enabled(\App\Module\Modules::MONITORING)) {
            $io->writeln('Module switched off, nothing to do.'); // HP-10: a disabled module runs no background work

            return 0;
        }
        $r = $this->evaluator->run();
        $io->writeln(sprintf('%d rule(s) evaluated: %d fired, %d repeated, %d resolved.', $r['evaluated'], $r['fired'], $r['repeated'], $r['resolved']));

        return 0;
    }
}
