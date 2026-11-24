<?php

declare(strict_types=1);

namespace App\Software;

use App\Entity\ExtensionInstallation;
use App\Entity\Service;
use App\Entity\WordpressInstall;
use App\Wordpress\WordpressInstalls;
use App\Hosting\Php\PhpFeed;
use App\Hosting\Php\PhpInventory;
use App\Hosting\Runtime\RuntimeCatalog;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Store\Store;
use App\Store\StoreCatalog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What runs where, from the data of the control plane: PHP services with their patch level, Node apps, databases, catalog templates and installed
 * store extensions. One list feeds the software inventory (`/system/software`), the update centre and the vulnerability match.
 *
 * The packages inside a cell (apt, npm, composer) come from nexusd `inventory.collect` (contracts/nexusd-ops.md); that operation is not part of
 * this stage. Until then a PHP service carries the packages of its runtime image (`ImageBaseline`), and a cell that recorded its own packages
 * (`spec.components`: name => version) replaces the baseline of those names.
 */
final readonly class InstalledSoftware
{
    /** Packages of the runtime images as built for this release (development default; real values come from `inventory.collect`) */
    public const IMAGE_BASELINE = ['openssl' => '3.0.15-1~deb12u1', 'nginx' => '1.26.2-1~deb12u1'];

    public function __construct(private EntityManagerInterface $em, private PhpInventory $php, private StoreCatalog $catalog)
    {
    }

    /**
     * @return list<array{
     *     componentId: string, kind: string, name: string, parentId: string|null, version: string, targetType: string, targetId: string, targetName: string,
     *     customerId: string, subscriptionId: string|null, projectId: string, environmentId: string|null, serviceId: string|null,
     *     latest: string|null, level: string|null, eolDate: string|null, security: bool, packages: list<array{ecosystem: string, name: string, version: string}>
     * }>
     */
    public function all(?\DateTimeImmutable $now = null): array
    {
        $rows = [];
        foreach ($this->em->getRepository(Service::class)->findAll() as $service) {
            if ($service->getStatus() === 'deleting') {
                continue;
            }
            $row = $this->ofService($service, $now);
            $row === null || array_push($rows, ...$row);
        }
        foreach ($this->em->getRepository(ExtensionInstallation::class)->findAll() as $installation) {
            in_array($installation->getStatus(), ['active', 'disabled'], true) && $rows[] = $this->ofExtension($installation);
        }

        foreach ($this->em->getRepository(WordpressInstall::class)->findAll() as $install) {
            $install->getScannedAt() !== null && $rows[] = $this->ofWordpress($install);
        }

        return $rows;
    }

    /**
     * A WordPress site (WordPress toolkit): the core is the component, `latest` is the core update. Core and plugins are packages of the
     * ecosystem `wordpress` for the vulnerability match; plugin and theme updates are applied on the WordPress page.
     *
     * @return array<string, mixed>
     */
    private function ofWordpress(WordpressInstall $i): array
    {
        $packages = [['ecosystem' => 'wordpress', 'name' => 'wordpress', 'version' => $i->getVersion()]];
        foreach ((array) ($i->getData()['plugins'] ?? []) as $plugin) {
            $packages[] = ['ecosystem' => 'wordpress', 'name' => (string) $plugin['slug'], 'version' => (string) $plugin['version']];
        }
        $latest = $i->getUpdateVersion();

        return [
            'componentId' => 'wordpress', 'kind' => 'app_package', 'name' => 'WordPress', 'parentId' => $i->getServiceId(), 'version' => $i->getVersion(),
            'targetType' => 'wordpress_install', 'targetId' => $i->getId(), 'targetName' => WordpressInstalls::host($i->getSiteUrl()),
            'customerId' => $i->customerId(), 'subscriptionId' => $i->subscriptionId(), 'projectId' => $i->projectId(), 'environmentId' => $i->getEnvironment()->getId(), 'serviceId' => $i->getServiceId(),
            'latest' => $latest, 'level' => $latest === null ? null : WordpressInstalls::level($i->getVersion(), $latest), 'eolDate' => null, 'security' => false, 'packages' => $packages,
        ];
    }

    /** @return list<array<string, mixed>>|null */
    private function ofService(Service $service, ?\DateTimeImmutable $now): ?array
    {
        $spec = $service->getSpec();
        $base = [
            'targetType' => 'service', 'targetId' => $service->getId(), 'targetName' => $service->getName(), 'customerId' => $service->customerId(), 'subscriptionId' => $service->subscriptionId(),
            'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(), 'serviceId' => $service->getId(), 'parentId' => null,
            'latest' => null, 'level' => null, 'eolDate' => null, 'security' => false, 'packages' => [],
        ];
        if (PhpInventory::isPhp($service)) {
            $row = $this->php->describe($service, $now);
            $php = RuntimeSpecs::phpFilled($spec['php'] ?? []);
            $latest = PhpFeed::latest($row['version']);
            $packages = [['ecosystem' => 'debian', 'name' => 'php', 'version' => $row['patchVersion']]];
            $baseline = self::IMAGE_BASELINE;
            $php['engine'] === 'php-fpm' || $baseline = array_diff_key($baseline, ['nginx' => 1]); // only php-fpm runs behind nginx
            foreach (array_replace($baseline, array_map('strval', (array) ($spec['components'] ?? []))) as $name => $version) {
                $packages[] = ['ecosystem' => 'debian', 'name' => (string) $name, 'version' => (string) $version];
            }

            return [array_replace($base, [
                'componentId' => 'php', 'kind' => 'runtime', 'name' => 'PHP', 'version' => $row['patchVersion'], 'latest' => version_compare($row['patchVersion'], $latest, '<') ? $latest : null, 'level' => 'patch',
                'eolDate' => RuntimeCatalog::PHP_VERSIONS[$row['version']] ?? null, 'security' => $row['security']['advisories'] !== [], 'packages' => $packages,
            ])];
        }
        if ($service->getKind() === 'app' && ($spec['runtime'] ?? null) === 'node' && isset($spec['node']['version'])) {
            $version = (string) $spec['node']['version'];

            return [array_replace($base, ['componentId' => 'node', 'kind' => 'runtime', 'name' => 'Node.js', 'version' => $version, 'eolDate' => RuntimeCatalog::NODE_VERSIONS[$version] ?? null, 'packages' => [['ecosystem' => 'debian', 'name' => 'nodejs', 'version' => $version]]])];
        }
        if ($service->isDatabase() && isset($spec['engine'], $spec['version'])) {
            return [array_replace($base, ['componentId' => (string) $spec['engine'], 'kind' => 'database', 'name' => $spec['engine'] === 'postgres' ? 'PostgreSQL' : 'MariaDB', 'version' => (string) $spec['version']])];
        }
        if ($service->getKind() === 'catalog' && isset($spec['catalogId'])) {
            $item = $this->catalog->template((string) $spec['catalogId']);
            $version = (string) ($spec['version'] ?? '');
            $latest = $item === null ? null : (string) ($item['version'] ?? '');

            return [array_replace($base, [
                'componentId' => (string) $spec['catalogId'], 'kind' => 'template', 'name' => (string) ($item['name'] ?? $spec['catalogId']), 'version' => $version,
                'latest' => $latest !== null && $latest !== '' && version_compare($version, $latest, '<') ? $latest : null, 'level' => $latest === null ? null : self::level($version, $latest),
            ])];
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function ofExtension(ExtensionInstallation $i): array
    {
        $item = $this->catalog->find($i->getStoreItemId());
        $release = $item === null ? null : Store::release($item);
        $latest = $release !== null && $release['digest'] !== $i->getDigest() && version_compare((string) $release['version'], $i->getVersion(), '>') ? (string) $release['version'] : null;
        $wordpress = str_contains(strtolower($i->getStoreItemId()), 'wordpress');

        return [
            'componentId' => $i->getStoreItemId(), 'kind' => 'extension', 'name' => $i->getName(), 'parentId' => null, 'version' => $i->getVersion(), 'targetType' => 'extension_installation', 'targetId' => $i->getId(), 'targetName' => $i->getName(),
            'customerId' => $i->customerId(), 'subscriptionId' => $i->subscriptionId(), 'projectId' => $i->projectId(), 'environmentId' => $i->getEnvironmentId(), 'serviceId' => $i->getServiceId(),
            'latest' => $latest, 'level' => $latest === null ? null : self::level($i->getVersion(), $latest), 'eolDate' => null, 'security' => false,
            'packages' => [['ecosystem' => $wordpress ? 'wordpress' : 'oci', 'name' => $wordpress ? 'wordpress' : strtolower($i->getStoreItemId()), 'version' => $i->getVersion()]],
        ];
    }

    /** patch | minor | major by the first differing number of two versions */
    public static function level(string $from, string $to): string
    {
        $a = explode('.', preg_replace('/[^0-9.]/', '', $from) ?? $from);
        $b = explode('.', preg_replace('/[^0-9.]/', '', $to) ?? $to);
        if (($a[0] ?? '') !== ($b[0] ?? '')) {
            return 'major';
        }

        return ($a[1] ?? '0') !== ($b[1] ?? '0') ? 'minor' : 'patch';
    }
}
