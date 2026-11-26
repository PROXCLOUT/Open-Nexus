<?php

declare(strict_types=1);

namespace App\Console;

use App\Reconcile\Reconciler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:reconcile', 'Poll nodes, report cell drift, check domain proofs and service health, apply backup retention, purge expired tokens (run hourly or more often)')]
final readonly class ReconcileCommand
{
    public function __construct(private Reconciler $reconciler)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $drift = $this->reconciler->run();
        $io->writeln($drift === 0 ? 'No drift.' : "{$drift} cell(s) drifting.");
        // a failed step is logged and the run went on (exit 0: cron must not treat one broken row as a crashed run)
        $failed = $this->reconciler->failures();
        $failed === [] || $io->warning('Steps with errors (see the log): '.implode(', ', $failed));

        return 0;
    }
}
