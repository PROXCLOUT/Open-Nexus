<?php

declare(strict_types=1);

namespace App\Ai\Net;

/** Resolves a host name to its addresses (replaced by a fake in tests, so no test ever depends on DNS). */
interface HostResolver
{
    /** @return list<string> IPv4/IPv6 addresses, empty if the name does not resolve */
    public function resolve(string $host): array;
}
