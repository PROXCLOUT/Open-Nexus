<?php

declare(strict_types=1);

namespace App\Console;

use App\Wordpress\WordpressMaintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:wordpress:run', 'WordPress toolkit: daily inventory, end forgotten maintenance modes, run policy-driven updates (run every few minutes)')]
final readonly class WordpressRunCommand
{
    public function __construct(private WordpressMaintenance $maintenance)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        foreach ($this->maintenance->run() as $what => $count) {
            $io->writeln(sprintf('%-16s %d', $what, $count));
        }

        return 0;
    }
}
