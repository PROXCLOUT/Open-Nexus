<?php

declare(strict_types=1);

namespace App\Console;

use App\Update\UpdateChecker;
use App\Update\UpdateRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:updates:check', 'Check the update feed and notify operators (run hourly)')]
final readonly class CheckUpdatesCommand
{
    public function __construct(private UpdateChecker $updates, private UpdateRun $run)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->run->finalize(); // outcome of an installer run that outlived its job
        $this->updates->check();
        $status = $this->updates->status();
        $io->writeln(sprintf(
            'channel=%s current=%s feed=%s available=%s',
            $status['channel'],
            $status['current'],
            $status['feedValid'] ? 'valid' : 'INVALID',
            $status['available']['version'] ?? 'none',
        ));

        return $status['feedValid'] ? 0 : 1;
    }
}
