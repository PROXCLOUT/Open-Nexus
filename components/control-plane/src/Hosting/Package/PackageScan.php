<?php

declare(strict_types=1);

namespace App\Hosting\Package;

use App\System\Settings;

/**
 * What a package resolution shows before anything is installed (`PackageScan`): licences against the policy, install scripts, checksums,
 * size. Known vulnerabilities (OSV) come from the node mirror's database, which is not connected yet: `osv.status` is `unavailable`
 * and nothing blocks on it. Licences and scripts are real.
 */
final readonly class PackageScan
{
    public const DEFAULT_LICENSES = ['MIT', 'ISC', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', '0BSD', 'CC0-1.0', 'Unlicense', 'MPL-2.0', 'BlueOak-1.0.0', 'Python-2.0', 'GPL-2.0-or-later', 'GPL-3.0-or-later', 'LGPL-2.1-or-later', 'LGPL-3.0-or-later'];

    public function __construct(private Settings $settings)
    {
    }

    /** @return list<string> allowed SPDX identifiers (`settings.store.allowedLicenses`) */
    public function allowedLicenses(): array
    {
        return $this->settings->getJson('store.allowedLicenses') ?? self::DEFAULT_LICENSES;
    }

    /**
     * @param array<string, mixed> $resolved the result of `package.resolve`
     *
     * @return array{scan: array<string, mixed>, blockReasons: list<string>}
     */
    public function scan(array $resolved, string $source): array
    {
        $allowed = $this->allowedLicenses();
        $tree = $resolved['tree'] ?? [];
        $root = $resolved['resolved'] ?? [];
        $licenses = [];
        $scripts = [];
        foreach ([$root + ['hasInstallScript' => false], ...$tree] as $component) {
            $spdx = (string) ($component['license'] ?? 'UNKNOWN');
            $licenses[$spdx] ??= ['spdx' => $spdx, 'allowed' => in_array($spdx, $allowed, true), 'packages' => 0];
            ++$licenses[$spdx]['packages'];
            ($component['hasInstallScript'] ?? false) && $scripts[] = ['package' => (string) ($component['name'] ?? ''), 'hook' => $source === 'apt' ? 'maintainer_script' : 'install'];
        }
        $reasons = [];
        array_filter($licenses, static fn (array $l) => !$l['allowed']) === [] || $reasons[] = 'license_forbidden';
        $verified = ($root['integrity'] ?? $root['sha256'] ?? null) !== null;

        return [
            'scan' => [
                'osv' => ['status' => 'unavailable', 'findings' => [], 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'databaseDate' => null],
                'licenses' => array_values($licenses),
                'scripts' => $scripts,
                'integrityVerified' => $verified,
                'transitiveCount' => count($tree),
                'totalSizeBytes' => isset($resolved['totalBytes']) ? (int) $resolved['totalBytes'] : null,
                'ageDays' => null,
                'permissions' => ['cell.filesystem.service', $source === 'npm' ? 'network.npm-mirror' : 'network.apt-snapshot'],
                'egress' => [],
            ],
            'blockReasons' => $verified ? $reasons : [...$reasons, 'integrity_mismatch'],
        ];
    }
}
