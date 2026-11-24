<?php

declare(strict_types=1);

namespace App\Software;

use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Event\Events;
use App\Hosting\Php\PhpMaintenance;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobQueue;
use App\System\Settings;
use App\Update\MaintenanceSettings;
use App\Update\MaintenanceWindow;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Updates by policy (contracts/software-and-bulk.md rules 1 and 3): customers are told about every update (`software.update_available`, `software.security_update_available`);
 * what the effective policy of the subscription and project allows is announced (`software.update_auto_scheduled`) and applied inside the maintenance window once
 * `notifyDaysBefore` days have passed. Automatic means PHP patch levels (never new features, never major versions); extensions need a person (they may ask for more rights).
 */
final readonly class SoftwareMaintenance
{
    public function __construct(
        private UpdateCenter $center,
        private UpdatePolicies $policies,
        private Events $events,
        private Settings $settings,
        private MaintenanceSettings $maintenance,
        private JobQueue $jobs,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /** @return int announcements published (available, auto scheduled) */
    public function announce(): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $slot = MaintenanceWindow::nextOrCurrent($this->maintenance->get()['window'], $now);
        $sent = 0;
        foreach ($this->center->everything() as $u) {
            $ids = $this->ids($u);
            $params = ['component' => $u['componentId'], 'version' => $u['toVersion'], 'service' => $u['name'], 'subscription' => $this->subscriptionName($u)];
            $key = $u['targetId'].':'.$u['toVersion'];
            $this->events->publish($u['security'] ? 'software.security_update_available' : 'software.update_available', $params + ($u['security'] ? [] : ['count' => 1]), $ids, 'software.update_available:'.$key) !== null && ++$sent;
            if ($u['autoEligible'] && $u['componentId'] === 'php' && $this->settings->get('software.announced.'.$key) === null) {
                $this->settings->set('software.announced.'.$key, $now->format('Y-m-d\TH:i:s\Z'));
                $start = $slot['start']->modify('+'.$this->notifyDays($u).' days');
                $this->events->publish('software.update_auto_scheduled', $params + ['start' => $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')], $ids, 'software.update_auto_scheduled:'.$key) !== null && ++$sent;
            }
        }

        return $sent;
    }

    /** @return int jobs started */
    public function autoUpdate(): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if (!MaintenanceWindow::contains($this->maintenance->get()['window'], $now)) {
            return 0;
        }
        $tried = [];
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'php.apply']) as $job) {
            ($job->getPayload()['reason'] ?? '') === 'auto' && $tried[($job->getPayload()['serviceId'] ?? '').':'.($job->getPayload()['toPatch'] ?? '')] = true;
        }
        $started = 0;
        foreach ($this->center->everything() as $u) {
            $key = $u['targetId'].':'.$u['toVersion'];
            $announced = $this->settings->get('software.announced.'.$key);
            if (!$u['autoEligible'] || !$u['applicable'] || $u['componentId'] !== 'php' || $announced === null || isset($tried[$key])) {
                continue;
            }
            if (new \DateTimeImmutable($announced) > $now->modify('-'.$this->notifyDays($u).' days')) {
                continue; // the customer has not had the announced time yet
            }
            $service = $this->em->find(Service::class, $u['targetId']);
            if ($service !== null && $service->getStatus() === 'online') {
                $this->start($service, $u);
                ++$started;
            }
        }

        return $started;
    }

    /** @param array<string, mixed> $u */
    private function start(Service $service, array $u): void
    {
        $this->jobs->enqueue(
            'php.apply', PhpMaintenance::ACTOR, $service->getEnvironment()->cellId().'/'.$service->getWorkload(),
            ['serviceId' => $service->getId(), 'php' => RuntimeSpecs::phpFilled($service->getSpec()['php'] ?? []), 'reason' => 'auto', 'toPatch' => $u['toVersion']],
            $service, ['type' => 'service', 'id' => $service->getId()],
        );
    }

    /** @param array<string, mixed> $u */
    private function notifyDays(array $u): int
    {
        $subscription = isset($u['scope']['subscriptionId']) ? $this->em->find(Subscription::class, $u['scope']['subscriptionId']) : null;
        $project = isset($u['scope']['projectId']) ? $this->em->find(\App\Entity\Project::class, $u['scope']['projectId']) : null;

        return $subscription === null ? 3 : $this->policies->effectiveLevel($subscription, $project)['notifyDaysBefore'];
    }

    /** @param array<string, mixed> $u @return array<string, string> */
    private function ids(array $u): array
    {
        return array_filter(['customerId' => $u['scope']['customerId'] ?? null, 'subscriptionId' => $u['scope']['subscriptionId'] ?? null, 'serviceId' => $u['scope']['serviceId'] ?? null], static fn (?string $v) => $v !== null);
    }

    /** @param array<string, mixed> $u */
    private function subscriptionName(array $u): string
    {
        return isset($u['scope']['subscriptionId']) ? ($this->em->find(Subscription::class, $u['scope']['subscriptionId'])?->getName() ?? '') : '';
    }
}
