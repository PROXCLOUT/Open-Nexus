<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\DnsResolver;

final class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, list<string>> name => TXT strings */
    public array $records = [];

    public function txt(string $name): array
    {
        return $this->records[$name] ?? [];
    }
}
