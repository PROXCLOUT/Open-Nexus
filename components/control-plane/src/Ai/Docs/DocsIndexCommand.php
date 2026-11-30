<?php

declare(strict_types=1);

namespace App\Ai\Docs;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:ai:docs-index', 'Chunk the handbook (docs/handbuch) for the assistant: audience, page, heading, anchor (run at deploy time)')]
final readonly class DocsIndexCommand
{
    public function __construct(private DocsIndex $index)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $chunks = $this->index->rebuild();
        $audiences = array_count_values(array_column($chunks, 'audience'));
        ksort($audiences);
        $io->writeln(sprintf('%d chunk(s) from %d page(s): %s', count($chunks), count(array_unique(array_column($chunks, 'page'))), implode(', ', array_map(static fn ($a, $n) => $a.' '.$n, array_keys($audiences), $audiences)) ?: 'none (no docs directory?)'));

        return 0;
    }
}
