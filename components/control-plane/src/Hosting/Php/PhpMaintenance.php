<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobQueue;
use App\Update\MaintenanceSettings;
use App\Update\MaintenanceWindow;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The regular PHP check (run with `nexus:maintenance:run`, also by `POST /system/php/check`): tells the people concerned about a vulnerable or
 * unsupported version (once per service and patch level) and, inside the maintenance window, applies patch updates where the plan allows it.
 */
final readonly class PhpMaintenance
{
    public const ACTOR = 'system';

    public function __construct(
        private PhpInventory $inventory,
        private Events $events,
        private JobQueue $jobs,
        private MaintenanceSettings $settings,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{vulnerable: int, eol: int, alerted: int} */
    public function alert(): array
    {
        $vulnerable = $eol = $alerted = 0;
        foreach ($this->inventory->services() as $service) {
            $row = $this->inventory->describe($service);
            $ids = self::ids($service);
            if ($row['security']['status'] === 'vulnerable') {
                ++$vulnerable;
                $fixed = array_reduce($row['security']['advisories'], static fn (?string $max, array $a) => $max === null || version_compare($a['fixedIn'], $max, '>') ? $a['fixedIn'] : $max);
                $event = $this->events->publish(
                    'php.vulnerable_version',
                    ['service' => $service->getName(), 'version' => $row['patchVersion'], 'cve' => implode(', ', array_column($row['security']['advisories'], 'id')), 'severity' => (string) $row['security']['worstSeverity'], 'fixedIn' => (string) $fixed, 'subscription' => $service->getSubscription()->getName()],
                    $ids,
                    'php.vulnerable_version:'.$service->getId().':'.$row['patchVersion'],
                );
                $event !== null && ++$alerted;
            }
            if ($row['eolStatus'] === 'eol') {
                ++$eol;
                $this->events->publish(
                    'software.eol_reached',
                    ['component' => 'php', 'version' => $row['version'], 'eolDate' => (string) (\App\Hosting\Runtime\RuntimeCatalog::PHP_VERSIONS[$row['version']] ?? ''), 'service' => $service->getName(), 'subscription' => $service->getSubscription()->getName()],
                    $ids,
                    'software.eol_reached:php:'.$service->getId().':'.$row['version'],
                ) === null || ++$alerted;
            }
        }

        return ['vulnerable' => $vulnerable, 'eol' => $eol, 'alerted' => $alerted];
    }

    /**
     * Patch updates (same minor version, nothing new) for services whose plan has automatic patch updates on, only inside the maintenance window.
     *
     * @return int number of jobs started
     */
    public function autoPatch(): int
    {
        $window = $this->settings->get()['window'];
        if (!MaintenanceWindow::contains($window, \DateTimeImmutable::createFromInterface($this->clock->now()))) {
            return 0;
        }
        $tried = $this->triedPatches();
        $started = 0;
        foreach ($this->inventory->services() as $service) {
            $row = $this->inventory->describe($service);
            $target = $row['upgrade']['patch'];
            if ($target === null || !$row['upgrade']['autoPatch'] || $service->getStatus() !== 'online' || isset($tried[$service->getId().':'.$target])) {
                continue;
            }
            $this->jobs->enqueue(
                'php.apply', self::ACTOR, $service->getEnvironment()->cellId().'/'.$service->getWorkload(),
                ['serviceId' => $service->getId(), 'php' => RuntimeSpecs::phpFilled($service->getSpec()['php'] ?? []), 'reason' => 'auto', 'toPatch' => $target],
                $service, ['type' => 'service', 'id' => $service->getId()],
            );
            ++$started;
        }

        return $started;
    }

    /** @return array<string, true> `serviceId:patch` of automatic jobs that ran or run already (a failed one is not repeated every few minutes) */
    private function triedPatches(): array
    {
        $tried = [];
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'php.apply']) as $job) {
            $p = $job->getPayload();
            ($p['reason'] ?? '') === 'auto' && $tried[($p['serviceId'] ?? '').':'.($p['toPatch'] ?? '')] = true;
        }

        return $tried;
    }

    /** @return array<string, string> */
    public static function ids(Service $service): array
    {
        return ['customerId' => $service->customerId(), 'subscriptionId' => (string) $service->subscriptionId(), 'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(), 'serviceId' => $service->getId()];
    }
}
