<?php

declare(strict_types=1);

namespace App\Ai\Net;

use App\Notification\Delivery\UrlGuard;
use App\System\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * SSRF guard for KI provider URLs (ADR-0009 no. 7). A target is allowed when
 *  - it is `https` and every address it resolves to is public, or
 *  - it is an address of the WireGuard network of the nodes (http or https), or
 *  - the operator allowed it explicitly: the AI cell (the address nexusd reports for `p-ai`, ADR-0026; `NEXUS_AI_OLLAMA_URL` overrides it) or an entry of `NEXUS_AI_ALLOWED_HOSTS` (`host:port`, comma separated).
 * Never allowed: userinfo in the URL, query or fragment, a host that resolves to a private/loopback/link-local address without being allowed above.
 * The caller connects to the vetted address (`connect()`), so DNS rebinding cannot swap it afterwards.
 */
final class AiTargetGuard
{
    /** @var list<string> */
    private array $allowed;

    public function __construct(
        private readonly HostResolver $resolver,
        #[Autowire('%env(NEXUS_AI_OLLAMA_URL)%')]
        private readonly string $cellUrl,
        #[Autowire('%env(NEXUS_AI_ALLOWED_HOSTS)%')]
        string $allowedHosts,
        #[Autowire('%env(NEXUS_WG_NETWORK)%')]
        private readonly string $wireguardNetwork,
        private readonly Settings $store,
    ) {
        $this->allowed = array_values(array_filter(array_map(static fn (string $h) => strtolower(trim($h)), explode(',', $allowedHosts))));
    }

    /** The base URL of the AI cell (an Ollama provider without its own URL) */
    public function cellUrl(): string
    {
        if ($this->cellUrl !== '') {
            return rtrim($this->cellUrl, '/');
        }
        $address = ($this->store->getJson('ai.runtime') ?? [])['address'] ?? null;

        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? 'http://'.$address.':11434' : '';
    }

    /**
     * @return array{url: string, host: string, port: int, ips: list<string>} normalized URL (no trailing slash) and the addresses to connect to
     *
     * @throws UnsafeTarget
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new UnsafeTarget('url');
        }
        $scheme = strtolower($parts['scheme']);
        in_array($scheme, ['http', 'https'], true) || throw new UnsafeTarget('scheme');
        $host = strtolower(trim($parts['host'], '[]'));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);
        $ips !== [] || throw new UnsafeTarget('unresolvable');

        $explicit = $this->explicitlyAllowed($scheme, $host, $port);
        foreach ($ips as $ip) {
            if ($explicit || $this->inWireguard($ip)) {
                continue;
            }
            $scheme === 'https' || throw new UnsafeTarget('scheme');
            UrlGuard::isPublic($ip) || throw new UnsafeTarget('private');
        }
        $normalized = $scheme.'://'.(str_contains($host, ':') ? '['.$host.']' : $host).(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($parts['path'] ?? '', '/');

        return ['url' => $normalized, 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    private function explicitlyAllowed(string $scheme, string $host, int $port): bool
    {
        $cell = parse_url($this->cellUrl());
        if ($cell !== false && isset($cell['host']) && strtolower($cell['host']) === $host && ($cell['port'] ?? ($cell['scheme'] === 'https' ? 443 : 80)) === $port && strtolower($cell['scheme']) === $scheme) {
            return true;
        }

        return in_array($host.':'.$port, $this->allowed, true);
    }

    private function inWireguard(string $ip): bool
    {
        return $this->wireguardNetwork !== '' && str_starts_with($ip, rtrim($this->wireguardNetwork, '.').'.');
    }
}
