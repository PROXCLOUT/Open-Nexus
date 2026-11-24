<?php

declare(strict_types=1);

namespace App\Backup;

use App\Api\ProblemException;
use App\Entity\Backup;
use App\Entity\BackupPolicy;
use App\Entity\BackupRun;
use App\Entity\BackupTarget;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\Wire;
use Doctrine\ORM\EntityManagerInterface;

/** Policies: schedule and scope handling, the 3-2-1 rule and the wire view. */
final readonly class BackupPolicies
{
    private const HOOK_KINDS = ['mariadb', 'postgres', 'valkey', 'files'];
    private const HOOK_ACTIONS = ['flush_lock', 'checkpoint', 'snapshot_only'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Friendly form or cron in, both out: `cron` is always set, the friendly fields are kept for the editor.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public function schedule(array $raw): array
    {
        $allowed = ['cron', 'frequency', 'at', 'weekday', 'dayOfMonth', 'timezone'];
        foreach (array_keys($raw) as $key) {
            in_array($key, $allowed, true) || throw ProblemException::invalid("schedule.{$key}", 'unknown field');
        }
        $tz = $raw['timezone'] ?? 'UTC';
        is_string($tz) && in_array($tz, \DateTimeZone::listIdentifiers(), true) || throw ProblemException::invalid('schedule.timezone', 'a time zone such as Europe/Berlin');
        $out = ['timezone' => $tz];
        if (isset($raw['frequency'])) {
            in_array($raw['frequency'], ['hourly', 'daily', 'weekly', 'monthly'], true) || throw ProblemException::invalid('schedule.frequency', 'one of: hourly, daily, weekly, monthly');
            isset($raw['weekday']) && (!is_int($raw['weekday']) || $raw['weekday'] < 0 || $raw['weekday'] > 6) && throw ProblemException::invalid('schedule.weekday', '0-6');
            isset($raw['dayOfMonth']) && (!is_int($raw['dayOfMonth']) || $raw['dayOfMonth'] < 1 || $raw['dayOfMonth'] > 28) && throw ProblemException::invalid('schedule.dayOfMonth', '1-28');
            $out += ['frequency' => $raw['frequency'], 'at' => $raw['at'] ?? '02:00'] + array_intersect_key($raw, ['weekday' => 1, 'dayOfMonth' => 1]);
            $out['cron'] = Cron::fromFrequency($out);
        } elseif (isset($raw['cron']) && is_string($raw['cron'])) {
            Cron::assertValid($raw['cron']);
            $out['cron'] = trim($raw['cron']);
            // not more often than every five minutes: a cron that fires within five minutes of itself is refused
            $runs = Cron::upcoming($out['cron'], new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')), $tz, 2);
            count($runs) === 2 && ($runs[1]->getTimestamp() - $runs[0]->getTimestamp()) < 300 && throw ProblemException::invalid('schedule.cron', 'at most every five minutes');
        } else {
            throw ProblemException::invalid('schedule', 'cron or frequency required');
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $raw
     *
     * @return array{enabled: bool, frequency: string, sample: string}
     */
    public function restoreTest(?array $raw): array
    {
        $raw ??= [];
        $enabled = $raw['enabled'] ?? true;
        $frequency = $raw['frequency'] ?? 'monthly';
        $sample = $raw['sample'] ?? 'random';
        is_bool($enabled) || throw ProblemException::invalid('restoreTest.enabled', 'boolean');
        in_array($frequency, ['weekly', 'monthly'], true) || throw ProblemException::invalid('restoreTest.frequency', 'weekly or monthly');
        in_array($sample, ['latest', 'random'], true) || throw ProblemException::invalid('restoreTest.sample', 'latest or random');

        return ['enabled' => $enabled, 'frequency' => $frequency, 'sample' => $sample];
    }

    /**
     * @param list<mixed>|null $raw
     *
     * @return list<array{serviceKind: string, action: string}>
     */
    public function hooks(?array $raw): array
    {
        $out = [];
        foreach ($raw ?? [] as $i => $hook) {
            is_array($hook) && in_array($hook['serviceKind'] ?? null, self::HOOK_KINDS, true) && in_array($hook['action'] ?? null, self::HOOK_ACTIONS, true) || throw ProblemException::invalid("consistencyHooks.{$i}", 'serviceKind and action');
            $out[] = ['serviceKind' => $hook['serviceKind'], 'action' => $hook['action']];
        }

        return $out;
    }

    public function nextRun(array $schedule, ?\DateTimeImmutable $after = null): ?\DateTimeImmutable
    {
        return Cron::next($schedule['cron'], $after ?? new \DateTimeImmutable(), $schedule['timezone'] ?? 'UTC');
    }

    public function nextRestoreTest(array $restoreTest, ?\DateTimeImmutable $after = null): ?\DateTimeImmutable
    {
        return $restoreTest['enabled'] ? ($after ?? new \DateTimeImmutable())->modify($restoreTest['frequency'] === 'weekly' ? '+7 days' : '+1 month') : null;
    }

    /** @return list<Environment> environments the policy covers (active, not quarantined); empty for `system` */
    public function environments(BackupPolicy $policy): array
    {
        $qb = $this->em->createQueryBuilder()->select('e')->from(Environment::class, 'e')->join('e.project', 'p')->where("e.status = 'active'");
        match ($policy->getScopeType()) {
            'environment' => $qb->andWhere('e.id = :id')->setParameter('id', $policy->getScopeId()),
            'project' => $qb->andWhere('p.id = :id')->setParameter('id', $policy->getScopeId()),
            'subscription' => $qb->andWhere('IDENTITY(p.subscription) = :id')->setParameter('id', $policy->getScopeId()),
            default => $qb->andWhere('1 = 0'),
        };

        return array_values(array_filter($qb->getQuery()->getResult(), static fn (Environment $e) => !$e->isQuarantined()));
    }

    /** The subject the scope names (to check access and plan limits) */
    public function subject(string $type, string $id): Subscription|Project|Environment
    {
        $class = ['subscription' => Subscription::class, 'project' => Project::class, 'environment' => Environment::class][$type];

        return $this->em->find($class, $id) ?? throw ProblemException::notFound($type.'.not_found');
    }

    /** @return list<BackupTarget> */
    public function targets(BackupPolicy $policy): array
    {
        $found = $policy->getTargetIds() === [] ? [] : $this->em->getRepository(BackupTarget::class)->findBy(['id' => $policy->getTargetIds()]);
        $byId = [];
        foreach ($found as $t) {
            $byId[$t->getId()] = $t;
        }

        return array_values(array_filter(array_map(static fn (string $id) => $byId[$id] ?? null, $policy->getTargetIds())));
    }

    /** @return list<BackupRun> the newest succeeded run per target and environment */
    public function latestRuns(BackupPolicy $policy): array
    {
        $runs = $this->em->getRepository(BackupRun::class)->findBy(['policy' => $policy, 'status' => 'succeeded'], ['startedAt' => 'DESC']);
        $seen = [];
        $out = [];
        foreach ($runs as $run) {
            $key = $run->getTarget()->getId().'/'.($run->getEnvironment()?->getId() ?? '');
            isset($seen[$key]) || ($seen[$key] = $out[] = $run);
        }

        return $out;
    }

    public function status(BackupPolicy $policy): string
    {
        return match (true) {
            !$policy->isEnabled() => 'paused',
            $policy->getConsecutiveFailures() > 0 => 'failing',
            default => 'ok',
        };
    }

    /**
     * 3-2-1: three copies (the live data, the local snapshot, one per external target with a successful run), two places (this server and the
     * external ones), one outside the server or immutable. Targets that are `unverified` (the daily credential may delete, N5) are not counted.
     *
     * @return array<string, mixed> `Rule321`
     */
    public function rule321(BackupPolicy $policy): array
    {
        $latest = $this->latestRuns($policy);
        $hasLocal = false;
        $external = [];
        foreach ($latest as $run) {
            $hasLocal = $hasLocal || $run->getBackup() !== null;
            $t = $run->getTarget();
            if ($t->isOffsite() && in_array($t->getStatus(), ['ok', 'degraded'], true) || $t->isImmutable() && $t->getStatus() !== 'unreachable') {
                $external[$t->getId()] = $t;
            }
        }
        $copies = 1 + ($hasLocal ? 1 : 0) + count($external);
        $places = 1 + count(array_unique(array_map(static fn (BackupTarget $t) => $t->locationKey(), $external)));
        $offsite = count($external);
        $missing = array_keys(array_filter(['copies' => $copies < 3, 'locations' => $places < 2, 'offsite' => $offsite < 1]));

        return [
            'satisfied' => $missing === [],
            'copies' => ['count' => $copies, 'required' => 3, 'ok' => $copies >= 3],
            'mediaOrLocations' => ['count' => $places, 'required' => 2, 'ok' => $places >= 2],
            'offsiteOrImmutable' => ['count' => $offsite, 'required' => 1, 'ok' => $offsite >= 1],
            'explanation' => $missing === [] ? ['key' => 'backup.rule321.satisfied', 'params' => new \stdClass()] : ['key' => 'backup.rule321.missing', 'params' => ['missing' => implode(',', $missing)]],
        ];
    }

    /** @return array<string, mixed> `BackupPolicy` */
    public function view(BackupPolicy $policy, bool $operator): array
    {
        $runs = $this->em->getRepository(BackupRun::class)->findBy(['policy' => $policy], ['startedAt' => 'DESC'], 1);

        return [
            'id' => $policy->getId(),
            'name' => $policy->getName(),
            'enabled' => $policy->isEnabled(),
            'scope' => ['type' => $policy->getScopeType(), 'id' => $policy->getScopeId()],
            'schedule' => $policy->getSchedule(),
            'retention' => $policy->getRetention(),
            'targetRefs' => array_map(static fn (BackupTarget $t) => ['id' => $t->getId(), 'name' => $t->getName(), 'type' => $t->getType(), 'regionKey' => $t->getRegionKey(), 'status' => $t->getStatus()], $this->targets($policy)),
            'consistencyHooks' => $policy->getConsistencyHooks(),
            'restoreTest' => $policy->getRestoreTest(),
            'includeDatabases' => $policy->includesDatabases(),
            'includeMail' => $policy->includesMail(),
            'status' => $this->status($policy),
            'rule321' => $this->rule321($policy),
            'lastRun' => isset($runs[0]) ? $runs[0]->toArray() : null,
            'lastRunAt' => Wire::iso($policy->getLastRunAt()),
            'lastSuccessAt' => Wire::iso($policy->getLastSuccessAt()),
            'nextRunAt' => $policy->isEnabled() ? Wire::iso($policy->getNextRunAt()) : null,
            'lastRestoreTestAt' => Wire::iso($policy->getLastRestoreTestAt()),
            'nextRestoreTestAt' => $policy->isEnabled() ? Wire::iso($policy->getNextRestoreTestAt()) : null,
            'diagnosis' => null,
        ];
    }

    /** Backups of the policy's environments that have a restic run: the ones that can be browsed and restored from a target */
    public function backupOfRun(BackupRun $run): ?Backup
    {
        return $run->getBackup();
    }
}
