<?php

declare(strict_types=1);

namespace App\Monitoring\Command;

use App\Monitoring\AlertEvaluator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:alerts:evaluate', 'Evaluate the alert rules (metrics, events, monitors): fire, repeat, resolve (every 30 s)')]
final readonly class AlertsEvaluateCommand
{
    public function __construct(private AlertEvaluator $evaluator)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $r = $this->evaluator->run();
        $io->writeln(sprintf('%d rule(s) evaluated: %d fired, %d repeated, %d resolved.', $r['evaluated'], $r['fired'], $r['repeated'], $r['resolved']));

        return 0;
    }
}
