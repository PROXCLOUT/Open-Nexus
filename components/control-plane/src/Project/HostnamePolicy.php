<?php

declare(strict_types=1);

namespace App\Project;

/** Hostnames users must not claim: the platform's own namespace (only SiteCreator hands out those) and the panel itself. */
final readonly class HostnamePolicy
{
    private string $baseDomain;
    /** @var list<string> */
    private array $reserved;

    public function __construct(string $baseDomain, string $panelUri)
    {
        $this->baseDomain = mb_strtolower($baseDomain);
        $this->reserved = array_values(array_filter(['localhost', parse_url($panelUri, PHP_URL_HOST) ?: null]));
    }

    public function isReserved(string $hostname): bool
    {
        $hostname = mb_strtolower(rtrim($hostname, '.'));

        return $hostname === $this->baseDomain
            || str_ends_with($hostname, '.'.$this->baseDomain)
            || in_array($hostname, $this->reserved, true);
    }
}
