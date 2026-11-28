<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

/**
 * SSRF guard for webhook targets: https only, and no address in a private, loopback, link-local or reserved range.
 * Delivery connects to the vetted IP (no second DNS lookup), so DNS rebinding cannot slip past the check.
 */
final readonly class UrlGuard
{
    /** @param bool $allowPrivate development only: permits http and private targets (NEXUS_WEBHOOK_ALLOW_PRIVATE, ignored when not in debug) */
    public function __construct(private bool $allowPrivate = false, private ?\Closure $resolver = null)
    {
    }

    /**
     * @return array{host: string, ips: list<string>} host as written in the URL, addresses it may be reached at
     *
     * @throws UnsafeWebhookUrl
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeWebhookUrl('host');
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($this->allowPrivate && $scheme === 'http')) {
            throw new UnsafeWebhookUrl('scheme');
        }
        $host = trim($parts['host'], '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
        if ($ips === []) {
            throw new UnsafeWebhookUrl('unresolvable');
        }
        foreach ($ips as $ip) {
            if (!$this->allowPrivate && !self::isPublic($ip)) {
                throw new UnsafeWebhookUrl('private');
            }
        }

        return ['host' => $host, 'ips' => $ips];
    }

    /** Development only (NEXUS_WEBHOOK_ALLOW_PRIVATE, never in prod): http and private targets are permitted */
    public function allowsPrivate(): bool
    {
        return $this->allowPrivate;
    }

    public static function isPublic(string $ip): bool
    {
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) { // IPv4-mapped IPv6
            return self::isPublic(inet_ntop(substr($packed, 12)));
        }
        if (strlen($packed) === 4 && ord($packed[0]) === 100 && (ord($packed[1]) & 0xC0) === 64) { // 100.64.0.0/10 carrier-grade NAT
            return false;
        }
        if (strlen($packed) === 4) {
            $a = ord($packed[0]);
            $b = ord($packed[1]);
            // multicast 224.0.0.0/4, IETF protocol assignments 192.0.0.0/24, benchmarking 198.18.0.0/15, 6to4 relay anycast 192.88.99.0/24
            if ($a >= 224 && $a <= 239 || $a === 192 && $b === 0 && ord($packed[2]) === 0 || $a === 198 && ($b & 0xFE) === 18 || $a === 192 && $b === 88 && ord($packed[2]) === 99) {
                return false;
            }
        }
        if (strlen($packed) === 16) {
            // Addresses that carry an IPv4 address a gateway would connect to: NAT64 (64:ff9b::/96, 64:ff9b:1::/48) and 6to4 (2002::/16) are as public as
            // the address inside; Teredo (2001::/32) and multicast (ff00::/8) are never a server (checkpoint 2, ST-09).
            if (str_starts_with($packed, "\x00\x64\xff\x9b")) {
                return self::isPublic(inet_ntop(substr($packed, 12)));
            }
            if (str_starts_with($packed, "\x20\x02")) {
                return self::isPublic(inet_ntop(substr($packed, 2, 4)));
            }
            if (str_starts_with($packed, "\x20\x01\x00\x00") || $packed[0] === "\xff") {
                return false;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        return array_values(array_filter($ips));
    }
}
