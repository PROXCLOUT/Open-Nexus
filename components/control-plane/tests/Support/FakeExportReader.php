<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Api\ProblemException;
use App\Download\ExportReader;
use App\Entity\Node;

/** The export stream of nexusd: serves `$size` bytes of `x` in chunks of 1 KiB (or fails when `$down`). */
final class FakeExportReader implements ExportReader
{
    public bool $down = false;
    public int $size = 2048;
    /** @var list<array{node: string, exportId: string, token: string}> */
    public array $reads = [];

    public function read(Node $node, string $exportId, string $transferToken): \Generator
    {
        $this->down && throw new ProblemException(502, 'download.unavailable');
        $this->reads[] = ['node' => $node->getId(), 'exportId' => $exportId, 'token' => $transferToken];
        for ($left = $this->size; $left > 0; $left -= 1024) {
            yield str_repeat('x', min(1024, $left));
        }
    }
}
