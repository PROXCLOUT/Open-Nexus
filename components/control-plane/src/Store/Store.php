<?php

declare(strict_types=1);

namespace App\Store;

/**
 * The Store catalog (contracts/openapi.yaml `StoreItem`): part of the image, identical for everybody. PLACEHOLDER: the
 * signed catalog feed with manifests and the tested compose templates arrive with the Store (Stufe 4); today the items
 * are fixed here, their digest is the hash of id and version.
 *
 * `kind: template` = one-click service (becomes a service `kind: catalog`), `kind: extension` = extension of a project.
 */
final class Store
{
    private const PLACEHOLDER = "# PLACEHOLDER template, replaced by the tested compose file of the image\nservices:\n  app:\n    image: %s\n";

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            self::makeTemplate('wordpress', 'WordPress', 'cms', '6.7', 80, 'wordpress:6.7', [
                self::field('adminEmail', 'email', true), self::field('adminPassword', 'secret', true), self::field('siteTitle', 'string', false, 'My site'),
            ], 512, 2, 1),
            self::makeTemplate('nextcloud', 'Nextcloud', 'files', '30', 80, 'nextcloud:30', [
                self::field('adminUser', 'string', false, 'admin'), self::field('adminPassword', 'secret', true),
            ], 1024, 10, 1),
            self::makeTemplate('vaultwarden', 'Vaultwarden', 'security', '1.32', 80, 'vaultwarden/server:1.32', [
                self::field('adminToken', 'secret', false),
            ], 128, 1, 0),
            self::makeTemplate('n8n', 'n8n', 'automation', '1.70', 5678, 'n8nio/n8n:1.70', [
                self::field('encryptionKey', 'secret', true),
            ], 512, 2, 0),
            self::makeTemplate('activepieces', 'Activepieces', 'automation', '0.35', 80, 'activepieces/activepieces:0.35', [
                self::field('encryptionKey', 'secret', true),
            ], 1024, 5, 1),
            self::makeTemplate('uptime-kuma', 'Uptime Kuma', 'monitoring', '1.23', 3001, 'louislam/uptime-kuma:1.23', [], 256, 1, 0),
            self::makeTemplate('plausible', 'Plausible', 'analytics', '2.1', 8000, 'ghcr.io/plausible/community-edition:v2.1', [
                self::field('adminEmail', 'email', true), self::field('secretKeyBase', 'secret', true),
            ], 1024, 5, 1),
            self::extension('opennexus.uptime-probe', 'Uptime Probe', 'monitoring', 'declarative', 'official', 'OpenNexus', ['service.read'], [], [
                ['1.0.0', ['service.read'], []],
                ['1.1.0', ['service.read'], []],
            ]),
            self::extension('acme.slack-notify', 'Slack Notify', 'integration', 'connector', 'verified', 'Acme GmbH', ['service.read', 'service.logs'], ['hooks.slack.com:443'], [
                ['1.0.0', ['service.read'], ['hooks.slack.com:443']],
                ['2.0.0', ['service.read', 'service.logs'], ['hooks.slack.com:443']], // more rights: never an automatic update
            ]),
            self::extension('community.log-export', 'Log Export', 'development', 'connector', 'community', 'Community', ['service.logs'], ['logs.example.org:443'], [
                ['0.3.0', ['service.logs'], ['logs.example.org:443']],
            ]),
            self::extension('opennexus.system-agent', 'System Agent', 'security', 'system', 'official', 'OpenNexus', ['system.read'], [], [
                ['1.0.0', ['system.read'], []],
            ]),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }

    /** One-click templates only (service `kind: catalog`) */
    public static function template(string $id): ?array
    {
        $item = self::find($id);

        return $item !== null && $item['kind'] === 'template' ? $item : null;
    }

    /**
     * A release of an extension: the newest one, or the given version.
     *
     * @return array{version: string, digest: string, permissions: list<string>, egress: list<string>}|null
     */
    public static function release(array $item, ?string $version = null): ?array
    {
        $releases = $item['releases'] ?? [];
        if ($version === null) {
            return $releases === [] ? null : end($releases);
        }
        foreach ($releases as $release) {
            if ($release['version'] === $version) {
                return $release;
            }
        }

        return null;
    }

    /** @return array<string, mixed> the public representation (`StoreItem`) */
    public static function view(array $item): array
    {
        unset($item['compose'], $item['port'], $item['releases'], $item['demo']);
        // operator presets never leave the server: not the default of a hidden input, not the repository the install script clones
        foreach ($item['inputs'] ?? [] as $n => $field) {
            ($field['hidden'] ?? false) === true && $item['inputs'][$n]['default'] = null;
        }
        isset($item['source']['git']) && $item['source'] = ['type' => $item['source']['type'] ?? 'script'];
        ($item['source']['type'] ?? '') === 'image' && $item['source']['env'] = (object) array_map(static fn (array $e) => isset($e['input']) ? ['input' => $e['input']] : (object) [], $item['source']['env'] ?? []); // fixed values of the operator stay on the server

        return $item;
    }

    /** @param list<array<string, mixed>> $inputs */
    private static function makeTemplate(string $id, string $name, string $category, string $version, int $port, string $image, array $inputs, int $memoryMB, int $diskGB, int $databases): array
    {
        foreach ($inputs as &$input) {
            $input['labelKey'] = "catalog.{$id}.input.{$input['key']}";
        }

        return [
            'id' => $id,
            'kind' => 'template',
            'name' => $name,
            'category' => $category,
            'descriptionKey' => "catalog.{$id}.description",
            'version' => $version,
            'icon' => $id,
            'trust' => 'official',
            'publisher' => 'OpenNexus',
            'channel' => 'stable',
            'digest' => self::digest($id, $version),
            'inputs' => $inputs,
            'minResources' => ['memoryMB' => $memoryMB, 'diskGB' => $diskGB],
            'databases' => $databases,
            'manifest' => null,
            'port' => $port,
            'compose' => sprintf(self::PLACEHOLDER, $image),
        ];
    }

    /**
     * @param list<string>                                               $permissions of the newest release
     * @param list<string>                                               $egress      of the newest release
     * @param non-empty-list<array{string, list<string>, list<string>}> $releases    [version, permissions, egress], oldest first
     */
    private static function extension(string $id, string $name, string $category, string $class, string $trust, string $publisher, array $permissions, array $egress, array $releases): array
    {
        $built = array_map(static fn (array $r) => ['version' => $r[0], 'digest' => self::digest($id, $r[0]), 'permissions' => $r[1], 'egress' => $r[2]], $releases);
        $latest = end($built);

        return [
            'id' => $id,
            'kind' => 'extension',
            'name' => $name,
            'category' => $category,
            'descriptionKey' => 'extension.'.str_replace('.', '_', $id).'.description',
            'version' => $latest['version'],
            'icon' => null,
            // invented entries (made-up publishers, repository on example.org): shown only in tests and on the fake dev stack, see StoreCatalog
            'demo' => true,
            'trust' => $trust,
            'publisher' => $publisher,
            'channel' => 'stable',
            'digest' => $latest['digest'],
            'inputs' => [],
            'manifest' => [
                'id' => $id, 'name' => $name, 'version' => $latest['version'], 'class' => $class, 'publisher' => $publisher,
                'source' => ['repository' => 'https://example.org/'.$id.'.git', 'commit' => substr(hash('sha256', $id.$latest['version']), 0, 40)],
                'license' => 'AGPL-3.0-or-later', 'digest' => $latest['digest'],
                'compatibility' => ['opennexus' => '>=1.0 <2.0', 'api' => 'v1'],
                'permissions' => $permissions, 'network' => ['egress' => $egress], 'resources' => ['memory_mb' => 64, 'cpu' => 0.1],
                'trust' => $trust, 'channel' => 'stable', 'support' => $trust === 'community' ? 'community' : 'maintained',
            ],
            'releases' => $built,
        ];
    }

    private static function digest(string $id, string $version): string
    {
        return 'sha256:'.hash('sha256', $id.'@'.$version);
    }

    /** @return array<string, mixed> */
    private static function field(string $key, string $type, bool $required, string|int|bool|null $default = null): array
    {
        return ['key' => $key, 'type' => $type, 'required' => $required, 'default' => $default];
    }
}
