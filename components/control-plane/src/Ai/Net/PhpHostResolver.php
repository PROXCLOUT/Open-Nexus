<?php

declare(strict_types=1);

namespace App\Ai\Net;

final class PhpHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        return array_values(array_filter($ips));
    }
}
