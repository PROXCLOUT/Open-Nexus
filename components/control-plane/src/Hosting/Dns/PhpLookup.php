<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

final class PhpLookup implements Lookup
{
    private const TYPES = ['A' => DNS_A, 'AAAA' => DNS_AAAA, 'MX' => DNS_MX, 'TXT' => DNS_TXT, 'CNAME' => DNS_CNAME, 'NS' => DNS_NS];

    public function nameservers(string $domain): array
    {
        return $this->records($domain, 'NS');
    }

    public function ptr(string $ip): array
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return [];
        }
        $name = strlen($packed) === 4
            ? implode('.', array_reverse(explode('.', $ip))).'.in-addr.arpa'
            : implode('.', array_reverse(str_split(bin2hex($packed)))).'.ip6.arpa';
        $found = @dns_get_record($name, DNS_PTR);

        return array_values(array_filter(array_map(static fn (array $r): string => strtolower(rtrim((string) ($r['target'] ?? ''), '.')), is_array($found) ? $found : []), static fn (string $v) => $v !== ''));
    }

    public function records(string $name, string $type): array
    {
        $found = @dns_get_record($name, self::TYPES[$type] ?? DNS_A);
        $out = [];
        foreach (is_array($found) ? $found : [] as $r) {
            $out[] = match ($type) {
                'A' => (string) ($r['ip'] ?? ''),
                'AAAA' => (string) ($r['ipv6'] ?? ''),
                'MX' => ($r['pri'] ?? 0).' '.strtolower(rtrim((string) ($r['target'] ?? ''), '.')),
                'TXT' => (string) ($r['txt'] ?? implode('', $r['entries'] ?? [])),
                default => strtolower(rtrim((string) ($r['target'] ?? ''), '.')),
            };
        }

        return array_values(array_filter($out, static fn (string $v) => $v !== ''));
    }
}
