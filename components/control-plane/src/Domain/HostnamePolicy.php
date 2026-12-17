<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Hostnames users must not claim: the platform's own namespace (only SiteCreator hands out those) and the panel itself.
 * One exception exists for operators: a server domain may be exactly ONE label below the base domain (`apps.<base>`, ADR-0019),
 * see `serverDomainLabel()`; ServerDomains adds the namespace checks (no project slug, no existing hostname).
 */
final readonly class HostnamePolicy
{
    private string $baseDomain;
    private string $panelHost;
    /** @var list<string> */
    private array $reserved;

    public function __construct(string $baseDomain, string $panelUri)
    {
        $this->baseDomain = mb_strtolower($baseDomain);
        $this->panelHost = mb_strtolower((string) (parse_url($panelUri, PHP_URL_HOST) ?: ''));
        $this->reserved = array_values(array_filter(['localhost', parse_url($panelUri, PHP_URL_HOST) ?: null]));
    }

    public function isReserved(string $hostname): bool
    {
        $hostname = mb_strtolower(rtrim($hostname, '.'));

        return $hostname === $this->baseDomain
            || str_ends_with($hostname, '.'.$this->baseDomain)
            || in_array($hostname, $this->reserved, true);
    }

    /** The label when `$hostname` is exactly one label below the base domain and not the panel host (`apps.<base>` => `apps`), else null. */
    public function serverDomainLabel(string $hostname): ?string
    {
        $hostname = mb_strtolower(rtrim($hostname, '.'));
        if ($hostname === $this->panelHost || !str_ends_with($hostname, '.'.$this->baseDomain)) {
            return null;
        }
        $label = substr($hostname, 0, -strlen('.'.$this->baseDomain));

        return $label !== '' && !str_contains($label, '.') ? $label : null;
    }

    /** The hostname below the base domain a project slug would put its platform addresses under (`<service>.<slug>.<base>`). */
    public function slugNamespace(string $slug): string
    {
        return mb_strtolower($slug).'.'.$this->baseDomain;
    }
}
