<?php

declare(strict_types=1);

namespace App\Console;

use App\Integration\Housekeeping;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:integrations:tick', 'Remove old delivery logs, remind about expiring service account tokens (run every few minutes)')]
final readonly class IntegrationsTickCommand
{
    public function __construct(private Housekeeping $housekeeping)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $r = $this->housekeeping->run();
        $io->writeln("{$r['pruned']} delivery log(s) removed, {$r['reminded']} token reminder(s) sent.");

        return 0;
    }
}
