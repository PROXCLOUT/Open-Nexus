<?php

declare(strict_types=1);

namespace App\Ai\Docs;

use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/** The index is cheap (about 120 small files): built with the cache, so the first question does not pay for it. A failure never breaks a deployment. */
final readonly class DocsCacheWarmer implements CacheWarmerInterface
{
    public function __construct(private DocsIndex $index)
    {
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        try {
            $this->index->rebuild();
        } catch (\Throwable) {
        }

        return [];
    }
}
