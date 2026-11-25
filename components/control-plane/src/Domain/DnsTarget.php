<?php

declare(strict_types=1);

namespace App\Domain;

use App\Hosting\Ingress\IngressSettings;

/**
 * Where customer domains must point. Behind a Cloudflare Tunnel that is the tunnel (`<tunnelId>.cfargotunnel.com`, proxied):
 * the host's public addresses are not reachable then. Otherwise IPv4, else IPv6, else an edge hostname.
 */
final readonly class DnsTarget
{
    public function __construct(
        private string $ipv4,
        private string $ipv6,
        private string $edgeHostname,
        private string $baseDomain,
        private ?IngressSettings $ingress = null,
    ) {
    }

    /** @return array{type: string, value: string} */
    public function describe(): array
    {
        $ingress = $this->ingress?->all() ?? [];
        $tunnelId = (string) ($ingress['tunnelId'] ?? '');
        if (($ingress['mode'] ?? null) === 'tunnel' && preg_match('/^[0-9a-f-]{36}$/', $tunnelId) === 1) {
            return ['type' => 'CNAME', 'value' => $tunnelId.'.cfargotunnel.com'];
        }

        return match (true) {
            $this->ipv4 !== '' => ['type' => 'A', 'value' => $this->ipv4],
            $this->ipv6 !== '' => ['type' => 'AAAA', 'value' => $this->ipv6],
            $this->edgeHostname !== '' => ['type' => 'CNAME', 'value' => $this->edgeHostname],
            default => ['type' => 'CNAME', 'value' => 'edge.'.$this->baseDomain],
        };
    }
}
