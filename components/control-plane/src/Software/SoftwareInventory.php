<?php

declare(strict_types=1);

namespace App\Software;

use App\Hosting\Runtime\RuntimeCatalog;
use App\Update\UpdateChecker;

/** The operator's view of everything installed: one `SoftwareComponent` per product with the versions in use, what is available and what is affected. */
final readonly class SoftwareInventory
{
    public function __construct(private InstalledSoftware $installed, private UpdateChecker $updates)
    {
    }

    /** @return list<array<string, mixed>> */
    public function components(?\DateTimeImmutable $now = null): array
    {
        $groups = [];
        foreach ($this->installed->all($now) as $row) {
            $groups[$row['kind'].'|'.$row['componentId']][] = $row;
        }
        $components = [];
        foreach ($groups as $rows) {
            $components[] = $this->component($rows, $now);
        }
        $components[] = $this->platform($now);
        usort($components, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $components;
    }

    /** @param list<array<string, mixed>> $rows @return array<string, mixed> */
    private function component(array $rows, ?\DateTimeImmutable $now): array
    {
        $versions = [];
        $projects = $services = [];
        $updates = 0;
        $security = false;
        $latest = null;
        foreach ($rows as $row) {
            $v = $row['version'];
            $versions[$v] ??= ['version' => $v, 'targets' => 0, 'eolDate' => $row['eolDate']];
            ++$versions[$v]['targets'];
            $eol = $row['eolDate'] !== null && RuntimeCatalog::eolStatus($row['eolDate'], $now) !== 'supported';
            if ($row['latest'] !== null || $row['security'] || $eol) {
                $projects[$row['projectId']] = true;
                $services[$row['serviceId'] ?? $row['targetId']] = true;
            }
            if ($row['latest'] !== null) {
                ++$updates;
                if ($latest === null || version_compare($row['latest'], $latest['version'], '>')) {
                    $latest = ['version' => $row['latest'], 'level' => $row['level'] ?? 'patch'];
                }
            }
            $security = $security || $row['security'];
        }
        $installed = array_values($versions);
        usort($installed, static fn (array $a, array $b) => version_compare($b['version'], $a['version']));
        $eolDates = array_filter(array_column($installed, 'eolDate'));
        $earliest = $eolDates === [] ? null : min($eolDates);
        $first = $rows[0];

        return [
            'id' => $first['componentId'], 'kind' => $first['kind'], 'name' => $first['name'], 'parentId' => $first['parentId'], 'installed' => $installed,
            'latest' => $latest === null ? null : $latest + ['publishedAt' => null], 'updatesAvailable' => $updates, 'security' => $security,
            'eolDate' => $earliest, 'eolStatus' => $earliest === null ? 'supported' : RuntimeCatalog::eolStatus($earliest, $now),
            'affectedProjects' => count($projects), 'affectedServices' => count($services),
        ];
    }

    /** @return array<string, mixed> */
    private function platform(?\DateTimeImmutable $now): array
    {
        $status = $this->updates->status();
        $available = $status['available'] ?? null;

        return [
            'id' => 'platform', 'kind' => 'platform', 'name' => 'OpenNexus', 'parentId' => null, 'installed' => [['version' => (string) $status['current'], 'targets' => 1, 'eolDate' => null]],
            'latest' => is_array($available) ? ['version' => (string) $available['version'], 'level' => InstalledSoftware::level((string) $status['current'], (string) $available['version']), 'publishedAt' => $available['publishedAt'] ?? null] : null,
            'updatesAvailable' => is_array($available) ? 1 : 0, 'security' => is_array($available) && (bool) $available['security'], 'eolDate' => null, 'eolStatus' => 'supported', 'affectedProjects' => 0, 'affectedServices' => 0,
        ];
    }
}
