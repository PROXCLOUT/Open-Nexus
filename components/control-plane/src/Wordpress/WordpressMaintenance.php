<?php

declare(strict_types=1);

namespace App\Wordpress;

use App\Entity\Environment;
use App\Entity\Service;
use App\Entity\WordpressInstall;
use App\Update\MaintenanceSettings;
use App\Update\MaintenanceWindow;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The regular WordPress run (a timer calls `nexus:wordpress:run` every few minutes): take the inventory of environments with WordPress once a day,
 * end maintenance modes that were forgotten, and apply plugin, theme and core patch updates that the update policy of the subscription or project
 * allows to run alone. Automatic updates run inside the maintenance window, never take a major release, and use the same job as a manual update
 * (snapshot, health check, rollback).
 */
final class WordpressMaintenance
{
    public const ACTOR = 'system';
    private const SCAN_EVERY = 86400;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WordpressInstalls $installs,
        private readonly WordpressUpdates $updates,
        private readonly MaintenanceSettings $maintenance,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return array{scanned: int, maintenanceEnded: int, updatesStarted: int} */
    public function run(): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return ['scanned' => $this->scan($now), 'maintenanceEnded' => $this->endMaintenance($now), 'updatesStarted' => $this->autoUpdate($now)];
    }

    private function scan(\DateTimeImmutable $now): int
    {
        $scanned = 0;
        $environments = [];
        foreach ($this->em->getRepository(WordpressInstall::class)->findAll() as $install) {
            $environments[$install->getEnvironment()->getId()] = $install->getEnvironment();
        }
        foreach ($this->em->getRepository(Service::class)->findBy(['kind' => 'catalog']) as $service) {
            ($service->getSpec()['catalogId'] ?? null) === 'wordpress' && $environments[$service->getEnvironment()->getId()] = $service->getEnvironment();
        }
        foreach ($environments as $environment) {
            /** @var Environment $environment */
            if ($environment->getStatus() === 'provisioning' || !$environment->isActive()) {
                continue;
            }
            $last = $this->installs->lastScan($environment);
            if ($last === null || $now->getTimestamp() - $last->getTimestamp() >= self::SCAN_EVERY) {
                $this->installs->scan($environment);
                ++$scanned;
            }
        }

        return $scanned;
    }

    private function endMaintenance(\DateTimeImmutable $now): int
    {
        $ended = 0;
        foreach ($this->em->getRepository(WordpressInstall::class)->findAll() as $install) {
            $until = $install->getMaintenanceEndsAt();
            if ($install->isMaintenance() && $until !== null && $until <= $now) {
                $this->updates->enqueueType('wordpress.maintenance', $install, self::ACTOR, ['enabled' => false, 'maxMinutes' => 5]);
                ++$ended;
            }
        }

        return $ended;
    }

    private function autoUpdate(\DateTimeImmutable $now): int
    {
        if (!MaintenanceWindow::contains($this->maintenance->get()['window'], $now)) {
            return 0;
        }
        $started = 0;
        foreach ($this->em->getRepository(WordpressInstall::class)->findAll() as $install) {
            $level = $this->installs->autoLevel($install);
            if ($level === 'off' || $install->getScannedAt() === null || $install->getEnvironment()->getStatus() === 'provisioning') {
                continue;
            }
            $payload = $this->eligible($install, $level);
            if ($payload === null || $this->tried($install, $payload)) {
                continue;
            }
            $this->updates->enqueue($install, self::ACTOR, $payload + ['reason' => 'auto']);
            ++$started;
        }

        return $started;
    }

    /**
     * What may run alone: patch-level core releases and non-breaking plugin and theme updates (`minor`), or only those that close an open vulnerability
     * (`security_only`).
     *
     * @return array<string, mixed>|null
     */
    private function eligible(WordpressInstall $install, string $level): ?array
    {
        $vulnerable = [];
        foreach ($this->installs->openFindings($install) as $f) {
            $vulnerable[$f->getComponent()] = true;
        }
        $data = $install->getData();
        $pick = static function (array $components) use ($level, $vulnerable): array {
            $slugs = [];
            foreach ($components as $c) {
                $to = $c['updateVersion'] ?? null;
                if ($to === null || WordpressInstalls::componentLevel((string) $c['version'], (string) $to) === 'major') {
                    continue;
                }
                ($level === 'minor' || isset($vulnerable[$c['slug']])) && $slugs[] = (string) $c['slug'];
            }

            return $slugs;
        };
        $plugins = $pick((array) ($data['plugins'] ?? []));
        $themes = $pick((array) ($data['themes'] ?? []));
        $to = $install->getUpdateVersion();
        $core = $to !== null && WordpressInstalls::level($install->getVersion(), $to) === 'patch' && ($level === 'minor' || isset($vulnerable['wordpress']));
        if ($plugins === [] && $themes === [] && !$core) {
            return null;
        }

        return ['core' => $core, 'plugins' => $plugins, 'themes' => $themes, 'versions' => $core ? ['core' => $to] : []];
    }

    /** One automatic attempt per set of versions: an update that failed or did not take does not start again every few minutes */
    private function tried(WordpressInstall $install, array $payload): bool
    {
        foreach ($this->em->getRepository(\App\Entity\Job::class)->findBy(['type' => 'wordpress.update']) as $job) {
            $p = $job->getPayload();
            if (($p['installId'] ?? null) === $install->getId() && ($p['reason'] ?? null) === 'auto' && ($p['core'] ?? false) === $payload['core']
                && ($p['plugins'] ?? []) === $payload['plugins'] && ($p['themes'] ?? []) === $payload['themes'] && ($p['versions'] ?? []) === $payload['versions']) {
                return true;
            }
        }

        return false;
    }
}
