<?php

declare(strict_types=1);

namespace App\SecurityOps\Command;

use App\SecurityOps\Waf\WafEventSimulator;
use App\Support\FakeBackendGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:waf:simulate', 'Write demo WAF hits against the existing domains (dev only; there is no real edge traffic in the fake stack)')]
final readonly class WafSimulateCommand
{
    public function __construct(private WafEventSimulator $simulator, private FakeBackendGuard $guard)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Hits per domain')] int $count = 200, #[Option(description: 'Days back')] int $days = 7, #[Option(description: 'Seed (same seed, same pattern)')] int $seed = 1): int
    {
        if (!$this->guard->allowsDemoData()) {
            $io->error($this->guard->refusal());

            return 1;
        }
        $io->writeln(sprintf('%d WAF hit(s) written.', $this->simulator->run($count, $days, $seed)));

        return 0;
    }
}
