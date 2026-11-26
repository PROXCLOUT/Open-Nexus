<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Tunnel;

/** A tunnel as the provider reports it (`status`: healthy, degraded, down, inactive). */
final readonly class ProviderTunnel
{
    public function __construct(public string $id, public string $name, public string $status)
    {
    }
}
