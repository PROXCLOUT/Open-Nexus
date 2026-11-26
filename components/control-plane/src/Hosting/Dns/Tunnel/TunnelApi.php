<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Tunnel;

use App\Hosting\Dns\ProviderException;

/**
 * Cloudflare Tunnels of an account (ADR-0025 §6): the list of tunnels and the tunnel configuration, whose `ingress` list holds the routes of the
 * public hostnames. The DNS record of a hostname is a separate thing (`ExternalDns`). Same error rules as `ExternalDns`: {@see ProviderException}, never provider text.
 */
interface TunnelApi
{
    /** @return list<ProviderTunnel> the tunnels of the account that are not deleted (all pages) */
    public function tunnels(string $type, #[\SensitiveParameter] string $token, string $accountId): array;

    /**
     * The `config` object of the tunnel (`ingress`: list of `{hostname?, service, path?, originRequest?}` ending in a rule without hostname, and other keys untouched).
     *
     * @return array<string, mixed>
     *
     * @throws ProviderException `dns.zone_not_at_provider` when the tunnel is gone
     */
    public function tunnelConfiguration(string $type, #[\SensitiveParameter] string $token, string $accountId, string $tunnelId): array;

    /** @param array<string, mixed> $config the whole `config` object (read first, change `ingress` only, write back) */
    public function putTunnelConfiguration(string $type, #[\SensitiveParameter] string $token, string $accountId, string $tunnelId, array $config): void;
}
