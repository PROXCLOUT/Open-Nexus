<?php

declare(strict_types=1);

namespace App\SecurityOps\Command;

use App\SecurityOps\Ips\IpsSimulator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:ips:simulate', 'Write demo bans (countries, ASN, origin local/community; dev only, no engine is touched)')]
final readonly class IpsSimulateCommand
{
    public function __construct(private IpsSimulator $simulator)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Number of bans')] int $count = 80, #[Option(description: 'Days back')] int $days = 7, #[Option(description: 'Seed (same seed, same pattern)')] int $seed = 1): int
    {
        $io->writeln(sprintf('%d ban(s) written.', $this->simulator->run($count, $days, $seed)));

        return 0;
    }
}
