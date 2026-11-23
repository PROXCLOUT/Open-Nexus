<?php

declare(strict_types=1);

namespace App\Console;

use App\Metrics\MetricSampler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:metrics:sample', 'Sample metrics of all nodes and cells (nexusd metrics.sample), roll up the retention tiers (run every 15-30 s)')]
final readonly class MetricsSampleCommand
{
    public function __construct(private MetricSampler $sampler)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->writeln($this->sampler->run().' point(s) written.');

        return 0;
    }
}
