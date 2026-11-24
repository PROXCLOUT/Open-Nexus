<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Hosting\Runtime\RuntimeCatalog;

/**
 * What the platform knows about PHP releases and their advisories. It stands in for the signed store feed with EOL data and the
 * CVE feed (contracts/security-ops.md section 8): same shape, embedded until the feeds are connected. Nothing here is ever
 * entered by a customer.
 *
 * Why this exists: remote-code-execution bugs of the CVE-2024-4577 class (argument injection through PHP-CGI) are fixed by a patch
 * release; an admin has to see which patch level every site runs and upgrade quickly. The platform never runs php-cgi (php-fpm or
 * FrankenPHP only), but a fixed patch level is still the only complete answer.
 */
final class PhpFeed
{
    /** Date of the data below: shown to the operator so that stale data is noticed */
    public const AS_OF = '2026-11-20';

    /** @var array<string, array{first: string, latest: string, latestAt: string}> minor => first release, newest patch, its date */
    private const RELEASES = [
        '8.1' => ['first' => '2021-11-25', 'latest' => '8.1.34', 'latestAt' => '2025-12-18'],
        '8.2' => ['first' => '2022-12-08', 'latest' => '8.2.30', 'latestAt' => '2025-12-18'],
        '8.3' => ['first' => '2023-11-23', 'latest' => '8.3.28', 'latestAt' => '2026-11-05'],
        '8.4' => ['first' => '2024-11-21', 'latest' => '8.4.15', 'latestAt' => '2026-11-05'],
        '8.5' => ['first' => '2025-11-20', 'latest' => '8.5.3', 'latestAt' => '2026-11-05'],
    ];

    /**
     * @var list<array{id: string, severity: string, cvss: float, kev: bool, fixedIn: array<string, string>, summaryKey: string}>
     *     `fixedIn`: per minor version the first patch release without the flaw (a minor version that is missing was never affected)
     */
    private const ADVISORIES = [
        ['id' => 'CVE-2024-4577', 'severity' => 'critical', 'cvss' => 9.8, 'kev' => true, 'fixedIn' => ['8.1' => '8.1.29', '8.2' => '8.2.20', '8.3' => '8.3.8'], 'summaryKey' => 'php.advisory.cve_2024_4577'],
        ['id' => 'CVE-2024-8926', 'severity' => 'high', 'cvss' => 8.8, 'kev' => false, 'fixedIn' => ['8.1' => '8.1.30', '8.2' => '8.2.24', '8.3' => '8.3.12'], 'summaryKey' => 'php.advisory.cve_2024_8926'],
    ];

    /** @return list<string> minor versions, oldest first */
    public static function minors(): array
    {
        return array_keys(RuntimeCatalog::PHP_VERSIONS);
    }

    public static function latest(string $minor): string
    {
        return self::RELEASES[$minor]['latest'] ?? throw new \InvalidArgumentException("unknown PHP version {$minor}");
    }

    /** @return array{first: string, latest: string, latestAt: string} */
    public static function release(string $minor): array
    {
        return self::RELEASES[$minor] ?? throw new \InvalidArgumentException("unknown PHP version {$minor}");
    }

    public static function minorOf(string $patch): string
    {
        return implode('.', array_slice(explode('.', $patch), 0, 2));
    }

    public static function isPatch(string $version): bool
    {
        return preg_match('/^8\.[1-5]\.[0-9]{1,2}$/', $version) === 1;
    }

    /**
     * Advisories that affect this exact patch level.
     *
     * @return list<array{id: string, severity: string, cvss: float, kev: bool, fixedIn: string, summaryKey: string}>
     */
    public static function advisoriesFor(string $patch): array
    {
        $minor = self::minorOf($patch);
        $found = [];
        foreach (self::ADVISORIES as $a) {
            $fixed = $a['fixedIn'][$minor] ?? null;
            if ($fixed !== null && version_compare($patch, $fixed, '<')) {
                $found[] = ['id' => $a['id'], 'severity' => $a['severity'], 'cvss' => $a['cvss'], 'kev' => $a['kev'], 'fixedIn' => $fixed, 'summaryKey' => $a['summaryKey']];
            }
        }

        return $found;
    }

    /** @param list<array{severity: string}> $advisories */
    public static function worstSeverity(array $advisories): ?string
    {
        foreach (['critical', 'high', 'medium', 'low'] as $level) {
            foreach ($advisories as $a) {
                if ($a['severity'] === $level) {
                    return $level;
                }
            }
        }

        return null;
    }

    /** @return 'ok'|'vulnerable'|'eol' vulnerable beats eol: a known flaw is the more urgent statement */
    public static function status(string $patch, ?\DateTimeImmutable $now = null): string
    {
        if (self::advisoriesFor($patch) !== []) {
            return 'vulnerable';
        }

        return RuntimeCatalog::isEol('php', self::minorOf($patch), $now) ? 'eol' : 'ok';
    }
}
