<?php

declare(strict_types=1);

namespace App\Domain;

final class PhpDnsResolver implements DnsResolver
{
    public function txt(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);
        if ($records === false) {
            return [];
        }

        return array_values(array_map(static fn (array $r): string => (string) ($r['txt'] ?? ''), $records));
    }
}
