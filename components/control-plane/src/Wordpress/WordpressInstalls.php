<?php

declare(strict_types=1);

namespace App\Wordpress;

use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\Vulnerability;
use App\Entity\VulnerabilityFinding;
use App\Entity\Wire;
use App\Entity\WordpressInstall;
use App\Event\Events;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Software\UpdatePolicies;
use App\Vulnerability\Matcher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The WordPress sites of the environments: finds them (nexusd `wp.inventory`, WP-CLI inside the cell, read only), keeps what the last scan saw and
 * shows it as `WordpressInstall`. Vulnerabilities come from the matcher of the update centre (core and plugins are packages of the ecosystem `wordpress`).
 */
final class WordpressInstalls
{
    /** Hardening checks `wp.hardening` can fix; the others are advice */
    public const FIXABLE = ['file_permissions', 'disallow_file_edit', 'xmlrpc_disabled', 'user_enumeration', 'config_protected', 'debug_off'];
    public const SCAN_INTERVAL = 300;
    private const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Cells $cells,
        private readonly Events $events,
        private readonly Matcher $matcher,
        private readonly UpdatePolicies $policies,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return list<Service> services of the environment that can hold a WordPress */
    public function services(Environment $environment): array
    {
        return array_values(array_filter(
            $this->em->getRepository(Service::class)->findBy(['environment' => $environment]),
            static fn (Service $s) => !$s->isDatabase() && in_array($s->getStatus(), ['online', 'stopped', 'deploying', 'error'], true) && $s->getStatus() !== 'deleting',
        ));
    }

    public function lastScan(Environment $environment): ?\DateTimeImmutable
    {
        $last = null;
        foreach ($this->em->getRepository(WordpressInstall::class)->findBy(['environment' => $environment]) as $install) {
            $at = $install->getScannedAt();
            $at !== null && ($last === null || $at > $last) && $last = $at;
        }

        return $last;
    }

    /**
     * Reads the sites of every service of the environment, keeps them, applies the hardening of a new store installation, matches the vulnerabilities
     * and announces updates and vulnerable plugins. A service that does not answer keeps its sites as they were.
     *
     * @return array{found: int, updated: int, removed: int, failed: int}
     */
    public function scan(Environment $environment): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $result = ['found' => 0, 'updated' => 0, 'removed' => 0, 'failed' => 0];
        foreach ($this->services($environment) as $service) {
            try {
                $inventory = $this->cells->call($service, 'wp.inventory'); // read only: no request id, every scan asks again
            } catch (NexusdException) {
                ++$result['failed'];
                continue;
            }
            $seen = [];
            foreach ($inventory['installs'] ?? [] as $wp) {
                $path = (string) $wp['path'];
                $seen[$path] = true;
                $install = $this->em->getRepository(WordpressInstall::class)->findOneBy(['serviceId' => $service->getId(), 'path' => $path]);
                if ($install === null) {
                    $install = new WordpressInstall($environment, $service->getId(), $path, $service->getKind() === 'catalog' && ($service->getSpec()['catalogId'] ?? null) === 'wordpress');
                    $this->em->persist($install);
                    ++$result['found'];
                } else {
                    ++$result['updated'];
                }
                $install->applyScan($wp, $now);
                $this->em->flush();
                $install->hasPendingHardening() && $this->hardenNew($service, $install);
            }
            foreach ($this->em->getRepository(WordpressInstall::class)->findBy(['serviceId' => $service->getId()]) as $gone) {
                if (!isset($seen[$gone->getPath()]) && $gone->getScannedAt() !== null) {
                    $this->em->remove($gone);
                    ++$result['removed'];
                }
            }
        }
        $this->em->flush();
        $result['found'] + $result['updated'] > 0 && $this->matcher->run();
        foreach ($this->em->getRepository(WordpressInstall::class)->findBy(['environment' => $environment]) as $install) {
            $this->announce($install);
        }

        return $result;
    }

    /**
     * Reads one site again (after an update or a hardening) and matches the vulnerabilities.
     *
     * @throws NexusdException `wp.install_not_found` when the site is gone
     */
    public function refresh(WordpressInstall $install): void
    {
        $service = $this->em->find(Service::class, $install->getServiceId()) ?? throw new NexusdException('service.not_found', 404);
        $inventory = $this->cells->call($service, 'wp.inventory', ['paths' => [$install->getPath()]]);
        $wp = $inventory['installs'][0] ?? throw new NexusdException('wp.install_not_found', 404);
        $install->applyScan($wp, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->em->flush();
        $this->matcher->run();
    }

    /** The recommended hardening of a fresh store installation (`hardening: recommended`) */
    private function hardenNew(Service $service, WordpressInstall $install): void
    {
        try {
            $r = $this->cells->call($service, 'wp.hardening', ['path' => $install->getPath(), 'checks' => self::FIXABLE, 'mode' => 'apply'], 'harden:'.$install->getId());
        } catch (NexusdException) {
            return; // the next scan tries again
        }
        $install->setPendingHardening(false);
        $data = $install->getData();
        $byId = array_column($r['results'] ?? [], 'status', 'id');
        $data['hardening'] = array_map(static fn (array $h) => ['id' => $h['id'], 'status' => $byId[$h['id']] ?? $h['status']], (array) ($data['hardening'] ?? []));
        $install->setData($data);
        $this->em->flush();
    }

    /** `wordpress.update_available` (once per set of versions) and `wordpress.vulnerable_plugin` (once per CVE and plugin) */
    public function announce(WordpressInstall $install): void
    {
        $ids = array_filter(['customerId' => $install->customerId(), 'subscriptionId' => $install->subscriptionId(), 'serviceId' => $install->getServiceId(), 'environmentId' => $install->getEnvironment()->getId()]);
        $site = self::host($install->getSiteUrl());
        $plugins = $this->updatable((array) ($install->getData()['plugins'] ?? []));
        $themes = $this->updatable((array) ($install->getData()['themes'] ?? []));
        $core = $install->getUpdateVersion();
        $findings = $this->openFindings($install);
        if ($core !== null || $plugins !== [] || $themes !== []) {
            $key = $install->getId().':'.($core ?? '-').':'.implode(',', array_map(static fn (array $c) => $c['slug'].'@'.$c['updateVersion'], [...$plugins, ...$themes]));
            $security = $findings !== [];
            $this->events->publish(
                'wordpress.update_available',
                ['site' => $site, 'core' => $core === null ? 'no' : 'yes', 'plugins' => count($plugins), 'themes' => count($themes), 'security' => $security ? 'yes' : 'no'],
                $ids, 'wordpress.update_available:'.$key, $security ? 'warning' : null,
            );
        }
        foreach ($findings as $f) {
            if ($f->getComponent() === 'wordpress') {
                continue;
            }
            $this->events->publish(
                'wordpress.vulnerable_plugin',
                ['site' => $site, 'plugin' => $f->getComponent(), 'version' => $f->getInstalledVersion(), 'severity' => $f->getSeverity(), 'fixedIn' => (string) $f->getFixedVersion(), 'cveId' => $f->getCveId()],
                $ids + ['cveId' => $f->getCveId()], 'wordpress.vulnerable_plugin:'.$install->getId().':'.$f->getCveId().':'.$f->getComponent(),
                in_array($f->getSeverity(), ['critical', 'high'], true) ? 'critical' : 'warning',
            );
        }
    }

    /** @param list<array<string, mixed>> $components @return list<array<string, mixed>> */
    private function updatable(array $components): array
    {
        return array_values(array_filter($components, static fn (array $c) => ($c['updateVersion'] ?? null) !== null));
    }

    /** @return list<VulnerabilityFinding> open findings of the site (core and plugins; themes are no package of the feed yet) */
    public function openFindings(WordpressInstall $install): array
    {
        return array_values(array_filter(
            $this->em->getRepository(VulnerabilityFinding::class)->findBy(['resourceId' => $install->getId()]),
            static fn (VulnerabilityFinding $f) => $f->getStatus() === 'open',
        ));
    }

    public static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : mb_substr($url, 0, 80);
    }

    /** WordPress names a release by its first two numbers: 6.4 to 6.7 is a major release, 6.4.1 to 6.4.2 a patch */
    public static function level(string $from, string $to): string
    {
        $a = array_pad(explode('.', $from), 2, '0');
        $b = array_pad(explode('.', $to), 2, '0');

        return $a[0] !== $b[0] || $a[1] !== $b[1] ? 'major' : 'patch';
    }

    /** Plugins and themes use semantic versions: the first number decides */
    public static function componentLevel(string $from, string $to): string
    {
        $a = explode('.', $from);
        $b = explode('.', $to);

        return ($a[0] ?? '') !== ($b[0] ?? '') ? 'major' : (($a[1] ?? '0') !== ($b[1] ?? '0') ? 'minor' : 'patch');
    }

    /**
     * `WordpressInstall` of the contract.
     *
     * @param bool $simple the plain version (customers who cannot manage the site): no version numbers in the summary
     *
     * @return array<string, mixed>
     */
    public function view(WordpressInstall $install, bool $simple = false): array
    {
        $data = $install->getData();
        $findings = $this->openFindings($install);
        $byComponent = [];
        $counts = array_fill_keys(self::SEVERITIES, 0);
        foreach ($findings as $f) {
            $vulnerability = $this->em->find(Vulnerability::class, $f->getCveId());
            $byComponent[$f->getComponent()][] = ['id' => $f->getCveId(), 'severity' => $f->getSeverity(), 'fixedIn' => $f->getFixedVersion(), 'kev' => $vulnerability?->isKev() ?? false];
            isset($counts[$f->getSeverity()]) && ++$counts[$f->getSeverity()];
        }
        $auto = $this->autoLevel($install);
        $component = function (array $c) use ($byComponent, $auto): array {
            $slug = (string) $c['slug'];
            $to = $c['updateVersion'] ?? null;
            $breaking = $to !== null && self::componentLevel((string) $c['version'], (string) $to) === 'major';
            $vulns = $byComponent[$slug] ?? [];

            return [
                'slug' => $slug, 'name' => ucwords(str_replace(['-', '_'], ' ', $slug)), 'version' => (string) $c['version'], 'active' => (bool) $c['active'],
                'updateVersion' => $to, 'updateBreaking' => $breaking, 'tested' => $c['tested'] ?? null,
                'autoUpdate' => $to !== null && !$breaking && ($auto === 'minor' || ($auto === 'security_only' && $vulns !== [])),
                'vulnerabilities' => $vulns,
            ];
        };
        $plugins = array_map($component, (array) ($data['plugins'] ?? []));
        $themes = array_map($component, (array) ($data['themes'] ?? []));
        $coreVulns = $byComponent['wordpress'] ?? [];
        $updates = ['core' => $install->getUpdateVersion() !== null, 'plugins' => count($this->updatable($plugins)), 'themes' => count($this->updatable($themes))];
        $vulnerable = array_sum($counts);

        return [
            'id' => $install->getId(), 'environmentId' => $install->getEnvironment()->getId(), 'serviceId' => $install->getServiceId(), 'path' => $install->getPath(),
            'version' => $install->getVersion(), 'updateVersion' => $install->getUpdateVersion(), 'siteUrl' => $install->getSiteUrl(), 'multisite' => $install->isMultisite(),
            'locale' => $install->getLocale(), 'phpVersion' => null,
            'maintenance' => ['enabled' => $install->isMaintenance(), 'endsAt' => Wire::iso($install->getMaintenanceEndsAt())],
            'plugins' => $plugins, 'themes' => $themes, 'updatesAvailable' => $updates, 'vulnerabilityCounts' => $counts,
            'hardening' => array_map(static fn (array $h) => [
                'id' => $h['id'], 'status' => $h['status'], 'titleKey' => 'wordpress.hardening.'.$h['id'].'.title', 'detail' => null, 'fixable' => in_array($h['id'], self::FIXABLE, true),
            ], (array) ($data['hardening'] ?? [])),
            'checksums' => (string) ($data['checksums'] ?? 'unknown'), 'updateType' => $install->getUpdateVersion() === null ? null : self::level($install->getVersion(), $install->getUpdateVersion()),
            'stagingEnvironmentId' => $install->getStagingEnvironmentId(), 'fromStoreTemplate' => $install->isFromStoreTemplate(),
            'summaryKey' => $this->summary($updates, $vulnerable, $coreVulns !== [], $simple),
            'scannedAt' => Wire::iso($install->getScannedAt()),
        ];
    }

    /** @param array{core: bool, plugins: int, themes: int} $updates @return array{key: string, params: array<string, int>} */
    private function summary(array $updates, int $vulnerable, bool $coreVulnerable, bool $simple): array
    {
        $count = (int) $updates['core'] + $updates['plugins'] + $updates['themes'];
        $kind = $vulnerable > 0 ? ($count > 0 ? 'security_updates' : 'vulnerable') : ($count > 0 ? 'updates' : 'current');

        return ['key' => 'wordpress.summary.'.$kind.($simple ? '.simple' : ''), 'params' => ['updates' => $count, 'vulnerabilities' => $vulnerable]];
    }

    /** 'off' | 'security_only' | 'minor': what the update policy of the subscription and project allows to run alone */
    public function autoLevel(WordpressInstall $install): string
    {
        $environment = $install->getEnvironment();

        return $this->policies->effectiveLevel($environment->getSubscription(), $environment->getProject())['auto'];
    }
}
