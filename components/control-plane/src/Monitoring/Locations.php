<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ProblemException;
use App\Entity\Monitor;
use App\Entity\MonitorLocation;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** Check locations: the builtin one (the control plane), agents with a one-time token (only its hash is kept), third parties; and who has gone silent. */
final readonly class Locations
{
    /** Longest a location may stay quiet before it is reported (in multiples of the shortest interval of its monitors) */
    private const SILENT_FACTOR = 2;
    /** Silent for this long: `unreachable` */
    private const UNREACHABLE_SECONDS = 1800;
    /** A new location has this long to report for the first time, besides the factor */
    private const GRACE_SECONDS = 60;

    public function __construct(private EntityManagerInterface $em, private Events $events)
    {
    }

    /** The control plane itself; created on first use, cannot be removed */
    public function builtin(): MonitorLocation
    {
        $builtin = $this->em->find(MonitorLocation::class, MonitorLocation::BUILTIN_ID);
        if ($builtin === null) {
            $this->em->persist($builtin = new MonitorLocation('Control plane', 'builtin', null, true, null, null, MonitorLocation::BUILTIN_ID));
            $this->em->flush();
        }

        return $builtin;
    }

    /** @return list<MonitorLocation> builtin first */
    public function all(): array
    {
        $this->builtin();

        return $this->em->createQuery('SELECT l FROM '.MonitorLocation::class." l ORDER BY CASE WHEN l.kind = 'builtin' THEN 0 ELSE 1 END, l.name, l.id")->getResult();
    }

    /** @throws ProblemException 404 */
    public function find(string $id): MonitorLocation
    {
        $this->builtin();

        return $this->em->find(MonitorLocation::class, $id) ?? throw ProblemException::notFound('monitor_location.not_found');
    }

    /** @return array{string, string} the token (shown once) and its prefix */
    public static function newToken(): array
    {
        $token = MonitorLocation::TOKEN_PREFIX.bin2hex(random_bytes(24));

        return [$token, substr($token, 0, 13)];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The enabled agent or third-party location a bearer token belongs to, or null. Compares hashes only. */
    public function byToken(string $token): ?MonitorLocation
    {
        if ($token === '') {
            return null;
        }
        $location = $this->em->getRepository(MonitorLocation::class)->findOneBy(['tokenHash' => self::hash($token)]);

        return $location !== null && $location->isEnabled() && $location->isExternal() ? $location : null;
    }

    /** @return list<string> ids of the enabled external locations */
    public function externalIds(): array
    {
        return array_map(static fn (MonitorLocation $l) => $l->getId(), array_filter($this->all(), static fn (MonitorLocation $l) => $l->isExternal() && $l->isEnabled()));
    }

    /** @return list<Monitor> */
    public function monitorsUsing(string $locationId): array
    {
        return array_values(array_filter(
            $this->em->getRepository(Monitor::class)->findAll(),
            static fn (Monitor $m) => in_array($locationId, $m->getLocations(), true),
        ));
    }

    /** Monitors that would have no external location left without this one */
    public function onlyExternal(string $locationId): array
    {
        $external = $this->externalIds();

        return array_values(array_filter($this->monitorsUsing($locationId), static fn (Monitor $m) => array_values(array_intersect($m->getLocations(), $external)) === [$locationId]));
    }

    /** Raises `monitor.location_silent` once per silence for agents that did not report within twice the shortest interval of their monitors */
    public function detectSilence(\DateTimeImmutable $now): int
    {
        $raised = 0;
        foreach ($this->all() as $location) {
            if (!$location->isExternal() || !$location->isEnabled()) {
                continue;
            }
            $monitors = array_filter($this->monitorsUsing($location->getId()), static fn (Monitor $m) => !$m->isPaused());
            if ($monitors === []) {
                continue;
            }
            $interval = min(array_map(static fn (Monitor $m) => $m->getIntervalSeconds(), $monitors));
            $since = $location->getLastSeenAt() ?? $location->getCreatedAt();
            $quiet = $now->getTimestamp() - $since->getTimestamp();
            if ($quiet <= self::SILENT_FACTOR * $interval + self::GRACE_SECONDS) {
                continue;
            }
            if ($location->getSilentNotifiedAt() === null) {
                $location->markSilent('silent', $now);
                $this->em->flush();
                $this->events->publish('monitor.location_silent', ['location' => $location->getName(), 'minutes' => intdiv($quiet, 60)], ['locationId' => $location->getId()], 'monitor.location_silent:'.$location->getId().':'.$since->getTimestamp());
                ++$raised;
            } elseif ($quiet >= self::UNREACHABLE_SECONDS && $location->getStatus() === 'silent') {
                $location->markSilent('unreachable', $location->getSilentNotifiedAt());
                $this->em->flush();
            }
        }

        return $raised;
    }
}
