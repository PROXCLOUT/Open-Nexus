<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

/** A zone as the provider reports it (Cloudflare: zone id, name, status, assigned nameservers). */
final readonly class ProviderZone
{
    public const STATUSES = ['pending', 'initializing', 'active', 'error', 'disabled'];

    /** @param list<string> $nameservers */
    public function __construct(public string $id, public string $name, public string $status, public array $nameservers = [], public ?string $accountId = null)
    {
    }
}
