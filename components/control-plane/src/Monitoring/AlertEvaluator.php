<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\AlertRule;
use App\Entity\Event;
use App\Entity\Incident;
use App\Entity\Monitor;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Evaluates the alert rules (`nexus:alerts:evaluate`):
 *
 * - `metric`: the newest measurement breaches the threshold continuously for `forSeconds` (the clock restarts when a value is fine or missing);
 * - `event`: at least `count` events of `eventKey` (`*` matches anything) of at least `minSeverity` within `withinSeconds`, read from the events table
 *   (a customer's rule sees the events of its own subscription, an operator's rule all; alert events never count, so rules cannot trigger each other);
 * - `monitor`: the monitor is `down`.
 *
 * Firing opens an incident and raises `alert.fired`; while it keeps firing and nobody acknowledged it, it repeats every `repeatMinutes`;
 * when the condition no longer holds the incident is resolved and `alert.resolved` follows. Disabled rules never fire (and a firing one is cleared silently).
 */
final readonly class AlertEvaluator
{
    private const EVENT_WINDOW_LIMIT = 5000;

    public function __construct(
        private EntityManagerInterface $em,
        private AlertTargets $targets,
        private AlertNotifier $notifier,
    ) {
    }

    /** @return array{evaluated: int, fired: int, resolved: int, repeated: int} */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $at = new \DateTimeImmutable('@'.$now);
        $stats = ['evaluated' => 0, 'fired' => 0, 'resolved' => 0, 'repeated' => 0];
        /** @var AlertRule $rule */
        foreach ($this->em->getRepository(AlertRule::class)->findAll() as $rule) {
            if (!$rule->isEnabled()) {
                $rule->isFiring() && $this->clearSilently($rule, $at);
                continue;
            }
            ++$stats['evaluated'];
            $breach = $this->breach($rule, $now);
            if ($breach['met']) {
                $rule->getBreachingSince() ?? $rule->breaching($at);
                $holds = $this->longEnough($rule, $at);
            } else {
                $rule->breaching(null);
                $holds = false;
            }
            if ($holds && !$rule->isFiring()) {
                $this->fire($rule, $breach, $at);
                ++$stats['fired'];
            } elseif ($holds && $rule->isFiring()) {
                $stats['repeated'] += $this->repeat($rule, $breach, $at) ? 1 : 0;
            } elseif (!$breach['met'] && $rule->isFiring()) {
                $this->resolve($rule, $at);
                ++$stats['resolved'];
            }
        }
        $this->em->flush();

        return $stats;
    }

    /**
     * The state of the condition right now, without side effects (also used by the test endpoint).
     *
     * @return array{met: bool, value: float|null, threshold: float|null, scope: string}
     */
    public function breach(AlertRule $rule, int $now): array
    {
        $c = $rule->getCondition();

        return match ($c['kind']) {
            'metric' => $this->metric($c, $now),
            'event' => $this->events($rule, $c, $now),
            default => $this->monitor($c),
        };
    }

    /** @return array{met: bool, value: float|null, threshold: float|null, scope: string} */
    private function metric(array $c, int $now): array
    {
        $latest = $this->targets->latest($c['scope']['type'], $c['scope']['id'], $c['metric'], $now);
        $value = $latest === null ? null : $latest[1];
        $met = $value !== null && ($c['operator'] === 'gt' ? $value > $c['threshold'] : $value < $c['threshold']);

        return ['met' => $met, 'value' => $value, 'threshold' => (float) $c['threshold'], 'scope' => $c['scope']['type'].':'.($this->targets->owner($c['scope']['type'], $c['scope']['id'])[1] ?? $c['scope']['id'])];
    }

    /** @return array{met: bool, value: float|null, threshold: float|null, scope: string} */
    private function events(AlertRule $rule, array $c, int $now): array
    {
        $qb = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')
            ->where('e.createdAt >= :since')->andWhere("e.key NOT LIKE 'alert.%'")
            ->setParameter('since', new \DateTimeImmutable('@'.($now - $c['withinSeconds'])))
            ->setMaxResults(self::EVENT_WINDOW_LIMIT);
        if ($rule->subscriptionId() !== null) {
            $qb->andWhere('e.subscriptionId = :sub')->setParameter('sub', $rule->subscriptionId());
        }
        $pattern = '/^'.str_replace('\*', '.*', preg_quote($c['eventKey'], '/')).'$/';
        $rank = AlertRules::SEVERITIES[$c['minSeverity']];
        $count = 0;
        /** @var Event $event */
        foreach ($qb->getQuery()->getResult() as $event) {
            if (preg_match($pattern, $event->getKey()) === 1 && (AlertRules::SEVERITIES[$event->getSeverity()] ?? 0) >= $rank) {
                ++$count;
            }
        }

        return ['met' => $count >= $c['count'], 'value' => (float) $count, 'threshold' => (float) $c['count'], 'scope' => $c['eventKey']];
    }

    /** @return array{met: bool, value: float|null, threshold: float|null, scope: string} */
    private function monitor(array $c): array
    {
        $monitor = $this->em->find(Monitor::class, $c['monitorId']);

        return ['met' => $monitor?->getStatus() === 'down', 'value' => null, 'threshold' => null, 'scope' => $monitor?->getName() ?? $c['monitorId']];
    }

    private function longEnough(AlertRule $rule, \DateTimeImmutable $now): bool
    {
        $c = $rule->getCondition();
        if ($c['kind'] !== 'metric') {
            return true; // events and monitors already carry their own time window
        }

        return $rule->getBreachingSince() !== null && $now->getTimestamp() - $rule->getBreachingSince()->getTimestamp() >= $c['forSeconds'];
    }

    /** @param array{met: bool, value: float|null, threshold: float|null, scope: string} $breach */
    private function fire(AlertRule $rule, array $breach, \DateTimeImmutable $now): void
    {
        $incident = new Incident('alert_rule', $rule->getId(), $rule->getSeverity(), $rule->getName(), $rule->customerId() ?: null, $rule->subscriptionId(), null, $now);
        $this->em->persist($incident);
        $rule->fire($incident->getId(), $now);
        $this->em->flush();
        $this->notifier->notify($rule, 'alert.fired', $this->params($rule, $breach), ['incidentId' => $incident->getId()], $now);
    }

    /** @param array{met: bool, value: float|null, threshold: float|null, scope: string} $breach */
    private function repeat(AlertRule $rule, array $breach, \DateTimeImmutable $now): bool
    {
        $incident = $rule->getIncidentId() === null ? null : $this->em->find(Incident::class, $rule->getIncidentId());
        if ($incident === null || $incident->isAcknowledged() || $now->getTimestamp() - ($incident->getLastNotifiedAt() ?? $now)->getTimestamp() < $rule->getRepeatMinutes() * 60) {
            return false; // acknowledged: no more repeats
        }
        $incident->notified($now);
        $rule->repeated($now);
        $this->em->flush();
        $this->notifier->notify($rule, 'alert.fired', $this->params($rule, $breach), ['incidentId' => $incident->getId()], $now);

        return true;
    }

    private function resolve(AlertRule $rule, \DateTimeImmutable $now): void
    {
        $incident = $rule->getIncidentId() === null ? null : $this->em->find(Incident::class, $rule->getIncidentId());
        $incident?->resolve($now);
        $rule->clear();
        $this->em->flush();
        $this->notifier->notify($rule, 'alert.resolved', ['rule' => $rule->getName(), 'durationSeconds' => $incident?->durationSeconds() ?? 0], $incident === null ? [] : ['incidentId' => $incident->getId()], $now);
    }

    private function clearSilently(AlertRule $rule, \DateTimeImmutable $now): void
    {
        $incident = $rule->getIncidentId() === null ? null : $this->em->find(Incident::class, $rule->getIncidentId());
        $incident?->isResolved() === false && $incident->resolve($now);
        $rule->clear();
    }

    /**
     * @param array{met: bool, value: float|null, threshold: float|null, scope: string} $breach
     *
     * @return array<string, scalar|null>
     */
    public function params(AlertRule $rule, array $breach): array
    {
        return ['rule' => $rule->getName(), 'severity' => $rule->getSeverity(), 'value' => $breach['value'] === null ? null : round($breach['value'], 2), 'threshold' => $breach['threshold'], 'scope' => $breach['scope']];
    }
}
