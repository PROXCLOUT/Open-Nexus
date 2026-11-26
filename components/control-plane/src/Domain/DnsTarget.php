<?php

declare(strict_types=1);

namespace App\Domain;

use App\Hosting\Ingress\IngressSettings;
use App\Node\PublicAddresses;

/**
 * Where customer domains must point. Behind a Cloudflare Tunnel that is the tunnel (`<tunnelId>.cfargotunnel.com`, proxied):
 * the host's public addresses are not reachable then. Otherwise IPv4, else IPv6, else an edge hostname.
 * The addresses are those of the local server (`nodes.public_ipv4/6`, set on the server page); the environment (`NEXUS_PUBLIC_IPV4/IPV6`) is the fallback.
 */
final readonly class DnsTarget
{
    public function __construct(
        private string $ipv4,
        private string $ipv6,
        private string $edgeHostname,
        private string $baseDomain,
        private ?IngressSettings $ingress = null,
        private ?PublicAddresses $addresses = null,
    ) {
    }

    /** The server's own IPv4 address (node, else environment) or `null`: the template variable `{{SERVER_IPV4}}` */
    public function ipv4(): ?string
    {
        $value = $this->addresses?->forLocal()['ipv4'] ?? ($this->ipv4 !== '' ? $this->ipv4 : null);

        return $value === '' ? null : $value;
    }

    public function ipv6(): ?string
    {
        $value = $this->addresses?->forLocal()['ipv6'] ?? ($this->ipv6 !== '' ? $this->ipv6 : null);

        return $value === '' ? null : $value;
    }

    /** `<tunnelId>.cfargotunnel.com` behind a Cloudflare Tunnel, else `null` */
    public function tunnelTarget(): ?string
    {
        $target = $this->describe();

        return str_ends_with($target['value'], '.cfargotunnel.com') ? $target['value'] : null;
    }

    /** @return array{type: string, value: string} */
    public function describe(): array
    {
        $ingress = $this->ingress?->all() ?? [];
        $tunnelId = (string) ($ingress['tunnelId'] ?? '');
        if (($ingress['mode'] ?? null) === 'tunnel' && preg_match('/^[0-9a-f-]{36}$/', $tunnelId) === 1) {
            return ['type' => 'CNAME', 'value' => $tunnelId.'.cfargotunnel.com'];
        }

        $own = $this->addresses?->forLocal();
        $ipv4 = $own['ipv4'] ?? $this->ipv4;
        $ipv6 = $own['ipv6'] ?? $this->ipv6;

        return match (true) {
            $ipv4 !== '' => ['type' => 'A', 'value' => $ipv4],
            $ipv6 !== '' => ['type' => 'AAAA', 'value' => $ipv6],
            $this->edgeHostname !== '' => ['type' => 'CNAME', 'value' => $this->edgeHostname],
            default => ['type' => 'CNAME', 'value' => 'edge.'.$this->baseDomain],
        };
    }
}
