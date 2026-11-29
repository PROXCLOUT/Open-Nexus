<?php

declare(strict_types=1);

namespace App\SecurityOps\Command;

use App\SecurityOps\Ips\IpsSimulator;
use App\Support\FakeBackendGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:ips:simulate', 'Write demo bans (countries, ASN, origin local/community; dev only, no engine is touched)')]
final readonly class IpsSimulateCommand
{
    public function __construct(private IpsSimulator $simulator, private FakeBackendGuard $guard)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Number of bans')] int $count = 80, #[Option(description: 'Days back')] int $days = 7, #[Option(description: 'Seed (same seed, same pattern)')] int $seed = 1): int
    {
        if (!$this->guard->allowsDemoData()) {
            $io->error($this->guard->refusal());

            return 1;
        }
        $io->writeln(sprintf('%d ban(s) written.', $this->simulator->run($count, $days, $seed)));

        return 0;
    }
}
