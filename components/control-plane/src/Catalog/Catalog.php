<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * The one-click catalog: part of the image, identical for everybody (contracts/openapi.yaml `CatalogItem`).
 * `compose` holds the template nexusd deploys (`workload.deploy` kind `catalog`). PLACEHOLDER: the templates below are
 * minimal stand-ins until the real, tested compose files are shipped with the image.
 */
final class Catalog
{
    private const PLACEHOLDER = "# PLACEHOLDER template, replaced by the tested compose file of the image\nservices:\n  app:\n    image: %s\n";

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            self::item('wordpress', 'WordPress', 'cms', '6.7', 80, 'wordpress:6.7', [
                self::field('adminEmail', 'email', true), self::field('adminPassword', 'secret', true), self::field('siteTitle', 'string', false, 'My site'),
            ], 512, 2, 1),
            self::item('nextcloud', 'Nextcloud', 'files', '30', 80, 'nextcloud:30', [
                self::field('adminUser', 'string', false, 'admin'), self::field('adminPassword', 'secret', true),
            ], 1024, 10, 1),
            self::item('vaultwarden', 'Vaultwarden', 'security', '1.32', 80, 'vaultwarden/server:1.32', [
                self::field('adminToken', 'secret', false),
            ], 128, 1, 0),
            self::item('n8n', 'n8n', 'automation', '1.70', 5678, 'n8nio/n8n:1.70', [
                self::field('encryptionKey', 'secret', true),
            ], 512, 2, 0),
            self::item('activepieces', 'Activepieces', 'automation', '0.35', 80, 'activepieces/activepieces:0.35', [
                self::field('encryptionKey', 'secret', true),
            ], 1024, 5, 1),
            self::item('uptime-kuma', 'Uptime Kuma', 'monitoring', '1.23', 3001, 'louislam/uptime-kuma:1.23', [], 256, 1, 0),
            self::item('plausible', 'Plausible', 'analytics', '2.1', 8000, 'ghcr.io/plausible/community-edition:v2.1', [
                self::field('adminEmail', 'email', true), self::field('secretKeyBase', 'secret', true),
            ], 1024, 5, 1),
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

    /** @return array<string, mixed> the public representation (without the compose template and port) */
    public static function publicView(array $item): array
    {
        unset($item['compose'], $item['port']);

        return $item;
    }

    /** @param list<array<string, mixed>> $inputs */
    private static function item(string $id, string $name, string $category, string $version, int $port, string $image, array $inputs, int $memoryMB, int $diskGB, int $databases): array
    {
        foreach ($inputs as &$input) {
            $input['labelKey'] = "catalog.{$id}.input.{$input['key']}";
        }

        return [
            'id' => $id,
            'name' => $name,
            'category' => $category,
            'descriptionKey' => "catalog.{$id}.description",
            'version' => $version,
            'icon' => $id,
            'inputs' => $inputs,
            'minResources' => ['memoryMB' => $memoryMB, 'diskGB' => $diskGB],
            'databases' => $databases,
            'port' => $port,
            'compose' => sprintf(self::PLACEHOLDER, $image),
        ];
    }

    /** @return array<string, mixed> */
    private static function field(string $key, string $type, bool $required, string|int|bool|null $default = null): array
    {
        return ['key' => $key, 'type' => $type, 'required' => $required, 'default' => $default];
    }
}
