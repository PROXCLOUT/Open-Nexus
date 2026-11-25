<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdException;

/**
 * The `wp.*` operations of nexusd (contracts/nexusd-ops.md, WordPress): a simulated WordPress per site, in memory. It answers like WP-CLI would for the
 * same state. A catalog service `wordpress` gets its site on the first inventory; `seed()` adds more.
 */
final class FakeWordpress
{
    public const DEFAULT_PATH = '/var/www/html';

    /** @var array<string, array<string, mixed>> `cell|service|path` => site */
    public array $sites = [];
    /** @var list<string> services (`cell|service`) that carry a catalog WordPress */
    private array $catalog = [];
    /** @var array<string, true> components whose simulated update fails (`plugin:slug`, `core`) */
    public array $failing = [];
    /** When set, the next `wp.inventory` with paths fails (health check after an update) */
    public bool $breakAfterUpdate = false;
    private bool $updated = false;
    public int $passwords = 0;

    public function catalogService(string $cell, string $service): void
    {
        $this->catalog[] = $cell.'|'.$service;
    }

    /** `cell.clone`: the sites (files and database) come along under the new cell name */
    public function cloneCell(string $from, string $to): void
    {
        foreach ($this->catalog as $entry) {
            str_starts_with($entry, $from.'|') && $this->catalog[] = $to.substr($entry, strlen($from));
        }
        foreach ($this->sites as $key => $site) {
            str_starts_with($key, $from.'|') && $this->sites[$to.substr($key, strlen($from))] = $site;
        }
    }

    /** @return array<string, mixed> */
    public function seed(string $cell, string $service, string $path = self::DEFAULT_PATH, string $version = '6.4.2'): array
    {
        return $this->sites[$cell.'|'.$service.'|'.$path] = [
            'version' => $version, 'coreUpdate' => $version === '6.7.1' ? null : '6.7.1', 'siteUrl' => 'https://shop.example.test', 'locale' => 'de_DE', 'multisite' => false, 'maintenance' => false,
            'plugins' => [
                'akismet' => ['version' => '5.3', 'update' => '5.3.5', 'tested' => '6.7', 'active' => true],
                'contact-form-7' => ['version' => '5.8.4', 'update' => '5.9.0', 'tested' => '6.4', 'active' => true],
                'woocommerce' => ['version' => '8.4.0', 'update' => '9.0.0', 'tested' => '6.4', 'active' => true],
                'hello' => ['version' => '1.7.2', 'update' => null, 'tested' => null, 'active' => false],
            ],
            'themes' => ['twentytwentyfour' => ['version' => '1.0', 'update' => '1.2', 'tested' => null, 'active' => true]],
            'hardening' => ['file_permissions' => 'fail', 'disallow_file_edit' => 'fail', 'xmlrpc_disabled' => 'fail', 'user_enumeration' => 'fail', 'config_protected' => 'ok', 'debug_off' => 'ok', 'default_admin' => 'fail', 'table_prefix' => 'fail'],
            'admins' => ['admin', 'redaktion'], 'rows' => ['wp_options' => 3, 'wp_posts' => 12],
        ];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    public function handle(string $op, array $args): array
    {
        $cell = (string) $args['cell'];
        $service = (string) $args['service'];
        if ($op === 'wp.inventory') {
            return $this->inventory($cell, $service, $args['paths'] ?? []);
        }
        $key = $cell.'|'.$service.'|'.$args['path'];
        $this->ensure($cell, $service);
        isset($this->sites[$key]) || throw new NexusdException('wp.install_not_found', 404);
        $site = &$this->sites[$key];

        return match ($op) {
            'wp.update' => $this->update($site, $args),
            'wp.maintenance' => ['enabled' => $site['maintenance'] = (bool) $args['enabled']],
            'wp.hardening' => $this->hardening($site, $args),
            'wp.admin.reset_password' => $this->password($site, $args['userLogin'] ?? null),
            'wp.search_replace' => $this->searchReplace($site, $args),
            default => throw new NexusdException('op.invalid', 400),
        };
    }

    private function ensure(string $cell, string $service): void
    {
        if (in_array($cell.'|'.$service, $this->catalog, true) && !isset($this->sites[$cell.'|'.$service.'|'.self::DEFAULT_PATH])) {
            $this->seed($cell, $service);
        }
    }

    /** @param list<string> $paths @return array<string, mixed> */
    private function inventory(string $cell, string $service, array $paths): array
    {
        $this->ensure($cell, $service);
        if ($paths !== [] && $this->breakAfterUpdate && $this->updated) {
            throw new NexusdException('wp.cli_failed', 409);
        }
        $installs = [];
        foreach ($this->sites as $key => $s) {
            [$c, $svc, $path] = explode('|', $key, 3);
            if ($c !== $cell || $svc !== $service || ($paths !== [] && !in_array($path, $paths, true))) {
                continue;
            }
            $component = static fn (array $m) => array_map(static fn (string $slug, array $c) => ['slug' => $slug, 'version' => $c['version'], 'active' => $c['active'], 'updateVersion' => $c['update'], 'tested' => $c['tested']], array_keys($m), array_values($m));
            $installs[] = [
                'path' => $path, 'version' => $s['version'], 'siteUrl' => $s['siteUrl'], 'multisite' => $s['multisite'], 'locale' => $s['locale'],
                'plugins' => $component($s['plugins']), 'themes' => $component($s['themes']),
                'core' => ['updateVersion' => $s['coreUpdate'], 'updateType' => $s['coreUpdate'] === null ? '' : 'major'],
                'hardening' => array_map(static fn (string $id, string $st) => ['id' => $id, 'status' => $st], array_keys($s['hardening']), array_values($s['hardening'])),
                'maintenance' => $s['maintenance'], 'checksums' => 'ok',
            ];
        }

        return ['installs' => $installs, 'scannedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $a @return array<string, mixed> */
    private function update(array &$site, array $a): array
    {
        $res = ['updated' => [], 'failed' => [], 'dbUpdated' => false];
        $this->updated = true;
        $bump = function (string $type, string $group) use (&$site, $a, &$res): void {
            $slugs = $a[$group];
            if ($slugs === ['*']) {
                $slugs = array_keys($site[$group]);
            }
            foreach ($slugs as $slug) {
                $c = &$site[$group][$slug];
                if (!isset($c)) {
                    $res['failed'][] = ['slug' => $slug, 'code' => 'not_installed'];
                } elseif ($c['update'] !== null) {
                    if (isset($this->failing[$type.':'.$slug])) {
                        $res['failed'][] = ['slug' => $slug, 'code' => 'download_failed'];
                    } else {
                        $res['updated'][] = ['type' => $type, 'slug' => $slug, 'from' => $c['version'], 'to' => $c['update']];
                        $c['version'] = $c['update'];
                        $c['update'] = null;
                    }
                }
                unset($c);
            }
        };
        switch ($a['mode']) {
            case 'core':
                $to = $a['core']['version'] ?? $site['coreUpdate'];
                if ($to !== null && $to !== $site['version']) {
                    if (isset($this->failing['core'])) {
                        $res['failed'][] = ['slug' => 'core', 'code' => 'download_failed'];
                    } else {
                        $res['updated'][] = ['type' => 'core', 'slug' => 'core', 'from' => $site['version'], 'to' => $to];
                        $site['version'] = $to;
                        $site['coreUpdate'] = null;
                        $res['dbUpdated'] = true;
                    }
                }
                break;
            case 'plugins':
                $bump('plugin', 'plugins');
                break;
            case 'themes':
                $bump('theme', 'themes');
                break;
            case 'plugin_state':
                isset($site['plugins'][$a['state']['slug']]) || throw new NexusdException('wp.cli_failed', 409);
                $site['plugins'][$a['state']['slug']]['active'] = (bool) $a['state']['active'];
                break;
        }

        return $res;
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $a @return array<string, mixed> */
    private function hardening(array &$site, array $a): array
    {
        $fixable = ['file_permissions', 'disallow_file_edit', 'xmlrpc_disabled', 'user_enumeration', 'config_protected', 'debug_off'];
        $out = [];
        foreach ($a['checks'] === [] ? array_keys($site['hardening']) : $a['checks'] as $id) {
            $changed = false;
            if ($a['mode'] === 'apply' && in_array($id, $fixable, true) && $site['hardening'][$id] !== 'ok') {
                $site['hardening'][$id] = 'ok';
                $changed = true;
            }
            $out[] = ['id' => $id, 'status' => $site['hardening'][$id], 'changed' => $changed, 'undo' => $changed ? 'undo '.$id : ''];
        }

        return ['results' => $out];
    }

    /** @param array<string, mixed> $site @return array<string, mixed> */
    private function password(array &$site, ?string $login): array
    {
        $login ??= $site['admins'][0];
        in_array($login, $site['admins'], true) || throw new NexusdException('wp.cli_failed', 409);

        return ['userLogin' => $login, 'password' => 'Fake-'.++$this->passwords.'-Pw-correct-horse'];
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $a @return array<string, mixed> */
    private function searchReplace(array &$site, array $a): array
    {
        $per = [];
        $total = 0;
        if (str_contains($site['siteUrl'], (string) $a['search'])) {
            foreach ($site['rows'] as $table => $n) {
                if ($n > 0) {
                    $per[] = ['table' => $table, 'count' => $n];
                    $total += $n;
                }
            }
            if (!$a['dryRun']) {
                $site['siteUrl'] = str_replace($a['search'], $a['replace'], $site['siteUrl']);
                $site['rows'] = array_map(static fn () => 0, $site['rows']);
            }
        }

        return ['matches' => $total, 'replacements' => $total, 'perTable' => $per];
    }
}
