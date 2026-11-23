<?php

declare(strict_types=1);

namespace App\Console;

use App\Policy\SecurityMaintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:security:run', 'Take over node audit events, sign a checkpoint (hourly) and copy the audit outside, expire grants and exceptions, run the security rules (every few minutes)')]
final readonly class SecurityRunCommand
{
    public function __construct(private SecurityMaintenance $maintenance)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Sign a checkpoint now')] bool $checkpoint = false): int
    {
        foreach ($this->maintenance->run($checkpoint) as $what => $count) {
            $io->writeln(sprintf('%-20s %d', $what, $count));
        }

        return 0;
    }
}
