<?php

declare(strict_types=1);

namespace App\Console;

use App\Hosting\Cron\CronService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:cron:tick', 'Start the cron jobs that are due in this minute (nexusd cron.run; run every 30 s, a job starts once per minute)')]
final readonly class CronTickCommand
{
    public function __construct(private CronService $cron)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->writeln($this->cron->tick(new \DateTimeImmutable())." run(s) started.");

        return 0;
    }
}
