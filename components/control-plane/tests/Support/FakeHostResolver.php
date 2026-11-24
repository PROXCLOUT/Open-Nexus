<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Ai\Net\HostResolver;

/** Host names resolve to a public address unless a test maps them (e.g. to a private one to prove the SSRF guard); no DNS in tests. */
final class FakeHostResolver implements HostResolver
{
    /** @var array<string, list<string>> */
    public array $map = [];

    public function resolve(string $host): array
    {
        return $this->map[$host] ?? ($host === 'unresolvable.example' ? [] : ['93.184.216.34']);
    }
}
