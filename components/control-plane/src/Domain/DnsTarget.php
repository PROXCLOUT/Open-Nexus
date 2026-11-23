<?php

declare(strict_types=1);

namespace App\Domain;

/** Where customer domains must point: IPv4, else IPv6, else an edge hostname. */
final readonly class DnsTarget
{
    public function __construct(
        private string $ipv4,
        private string $ipv6,
        private string $edgeHostname,
        private string $baseDomain,
    ) {
    }

    /** @return array{type: string, value: string} */
    public function describe(): array
    {
        return match (true) {
            $this->ipv4 !== '' => ['type' => 'A', 'value' => $this->ipv4],
            $this->ipv6 !== '' => ['type' => 'AAAA', 'value' => $this->ipv6],
            $this->edgeHostname !== '' => ['type' => 'CNAME', 'value' => $this->edgeHostname],
            default => ['type' => 'CNAME', 'value' => 'edge.'.$this->baseDomain],
        };
    }
}
