<?php

declare(strict_types=1);

namespace App\Integration\Net;

use App\Ai\Net\HostResolver;
use App\Notification\Delivery\UrlGuard;

/**
 * SSRF guard of integrations (contracts/integrations.md, section 1): the same rules as webhooks and the KI providers. `https` only, no userinfo,
 * every address the host resolves to must be public (private, loopback, link-local, reserved, CGNAT and IPv4-mapped IPv6 are refused), and the
 * caller connects to the vetted address, never to a second DNS answer. The host must belong to the integration (`baseUrl` or its egress allowlist).
 * Development only: `NEXUS_WEBHOOK_ALLOW_PRIVATE=1` (ignored in prod) permits http and private targets.
 */
final readonly class EgressGuard
{
    public function __construct(private HostResolver $resolver, private UrlGuard $webhooks)
    {
    }

    /**
     * @param list<string> $allowedHosts host names the target may have (empty: any, used when saving a base URL)
     *
     * @return array{url: string, scheme: string, host: string, port: int, ips: list<string>}
     *
     * @throws UnsafeEgress
     */
    public function check(string $url, array $allowedHosts = []): array
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new UnsafeEgress('url');
        }
        $scheme = strtolower($parts['scheme']);
        $private = $this->webhooks->allowsPrivate();
        $scheme === 'https' || $private && $scheme === 'http' || throw new UnsafeEgress('scheme');
        $host = strtolower(trim($parts['host'], '[]'));
        $allowedHosts === [] || in_array($host, array_map('strtolower', $allowedHosts), true) || throw new UnsafeEgress('host_not_allowed');
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);
        $ips !== [] || throw new UnsafeEgress('unresolvable');
        foreach ($ips as $ip) {
            $private || UrlGuard::isPublic($ip) || throw new UnsafeEgress('private');
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return ['url' => $url, 'scheme' => $scheme, 'host' => $host, 'port' => $port, 'ips' => array_values($ips)];
    }
}
