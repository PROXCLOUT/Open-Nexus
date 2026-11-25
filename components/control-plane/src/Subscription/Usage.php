<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Api\ProblemException;
use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\Wire;
use App\Event\Events;
use App\Store\Store;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a subscription, project or environment uses against its limits; raises `limit.exceeded` and `subscription.quota_exceeded`.
 * Limits are a ceiling (subscription) narrowed by the project: a new resource must fit both.
 */
final readonly class Usage
{
    /** states of an environment or project that waits for purge: it no longer counts against limits */
    public const GONE = ['pending_deletion', 'deleting'];
    /** limit key => usage resource name (events.md) */
    private const RESOURCES = ['maxServices' => 'services', 'maxDomains' => 'domains', 'maxDatabases' => 'databases', 'maxTemporaryAddresses' => 'temporaryAddresses'];

    public function __construct(private EntityManagerInterface $em, private Events $events)
    {
    }

    /**
     * Services without databases, customer domains, databases (incl. those of catalog services) of everything below the scope.
     * Resources waiting for purge (service `deleting`, environment or project `pending_deletion`/`deleting`) do not count against limits;
     * with `$pending` the same counts are returned for exactly those resources. Their disk stays counted until the purge.
     *
     * @return array{services: int, domains: int, databases: int, temporaryAddresses: int}
     */
    public function counts(Subscription|Project|Environment $scope, bool $pending = false): array
    {
        $services = $this->scoped(Service::class, 'x.environment', $scope, '1 = 1', $pending);
        $databases = 0;
        $plain = 0;
        foreach ($services as $service) {
            if ($service->isDatabase()) {
                ++$databases;
                continue;
            }
            ++$plain;
            $databases += $service->getKind() === 'catalog' ? (int) (Store::template($service->getSpec()['catalogId'])['databases'] ?? 0) : 0;
        }

        return [
            'services' => $plain,
            'domains' => count(array_filter($this->scoped(Domain::class, 'x.environment', $scope, '1 = 1', $pending), static fn (Domain $d) => !$d->isPlatform())),
            'databases' => $databases,
            'temporaryAddresses' => count(array_filter($this->scoped(Domain::class, 'x.environment', $scope, '1 = 1', $pending), static fn (Domain $d) => $d->isTemporary() && !$d->isAutoIssued())),
        ];
    }

    /** @return array<string, mixed> the API `Usage` object (CPU, memory and disk are not measured yet) */
    public function forApi(Subscription|Project|Environment $scope): array
    {
        $backups = $this->scoped(Backup::class, 'x.environment', $scope, "x.status = 'ready'");
        usort($backups, static fn (Backup $a, Backup $b) => $b->getCreatedAt() <=> $a->getCreatedAt());
        $tested = array_values(array_filter(array_map(static fn (Backup $b) => $b->isRestoreProven() ? $b->getRestoreTestedAt() : null, $backups)));
        $projects = $scope instanceof Subscription ? $this->projectCount($scope) : 1;

        return $this->counts($scope) + [
            'cpuPercent' => null,
            'memoryMB' => 0,
            'diskGB' => 0,
            'projects' => $projects,
            'environments' => $this->environmentCount($scope),
            'pendingDeletion' => $this->counts($scope, true) + ['projects' => $this->pendingProjects($scope), 'environments' => $this->environmentCount($scope, true)],
            'lastBackupAt' => Wire::iso(($backups[0] ?? null)?->getCreatedAt()),
            'lastRestoreTestAt' => Wire::iso($tested === [] ? null : max($tested)),
        ];
    }

    /** Projects of the subscription that are not waiting for purge (`maxProjects`) */
    public function projectCount(Subscription $subscription): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(p.id)')->from(Project::class, 'p')->where('p.subscription = :s')->andWhere('p.status NOT IN (:gone)')
            ->setParameter('s', $subscription)->setParameter('gone', self::GONE)->getQuery()->getSingleScalarResult();
    }

    private function pendingProjects(Subscription|Project|Environment $scope): int
    {
        return $scope instanceof Subscription
            ? (int) $this->em->createQueryBuilder()->select('COUNT(p.id)')->from(Project::class, 'p')->where('p.subscription = :s')->andWhere('p.status IN (:gone)')
                ->setParameter('s', $scope)->setParameter('gone', self::GONE)->getQuery()->getSingleScalarResult()
            : 0;
    }

    /** Environments below the scope that are not waiting for purge (`$pending`: only those) */
    public function environmentCount(Subscription|Project|Environment $scope, bool $pending = false): int
    {
        if ($scope instanceof Environment) {
            return $pending === in_array($scope->getStatus(), self::GONE, true) ? 1 : 0;
        }
        $in = $pending ? 'IN' : 'NOT IN';
        $qb = $this->em->createQueryBuilder()->select('COUNT(e.id)')->from(Environment::class, 'e')->join('e.project', 'p')
            ->where("(e.status {$in} (:gone) ".($pending ? 'OR' : 'AND')." p.status {$in} (:gone))")->setParameter('gone', self::GONE);
        $scope instanceof Project ? $qb->andWhere('p = :s') : $qb->andWhere('p.subscription = :s');

        return (int) $qb->setParameter('s', $scope)->getQuery()->getSingleScalarResult();
    }

    /**
     * Refuses to add more than the limits allow: the subscription's ceiling and, when set, the project's own limit.
     *
     * @param string $limit maxServices|maxDomains|maxDatabases|maxTemporaryAddresses
     *
     * @throws ProblemException 409 limit.exceeded
     */
    public function assertRoom(Environment $environment, string $limit, int $add = 1): void
    {
        $project = $environment->getProject();
        foreach ([[$project->getSubscription(), $project->getSubscription()->effectiveLimits()[$limit]], [$project, $project->effectiveLimits()[$limit]]] as [$scope, $max]) {
            $used = $this->counts($scope)[self::RESOURCES[$limit]];
            if ($used + $add > $max) {
                $this->announce($project->getSubscription(), $limit, $used, $max);

                throw ProblemException::conflict('limit.exceeded', ['limit' => $limit, 'max' => $max]);
            }
        }
    }

    /** @return list<array{limit: string, used: int, max: int}> countable limits that are currently exceeded (after a plan or limit change) */
    public function exceeded(Subscription $subscription): array
    {
        $counts = $this->counts($subscription);
        $limits = $subscription->effectiveLimits();
        $result = [];
        foreach (self::RESOURCES as $limit => $resource) {
            if ($counts[$resource] > $limits[$limit]) {
                $result[] = ['limit' => $limit, 'used' => $counts[$resource], 'max' => $limits[$limit]];
            }
        }

        return $result;
    }

    /** `subscription.quota_exceeded`, once per resource and day */
    public function announce(Subscription $subscription, string $limit, int $used, int|float $max): void
    {
        $resource = self::RESOURCES[$limit];
        $this->events->publish(
            'subscription.quota_exceeded',
            ['subscription' => $subscription->getName(), 'resource' => $resource, 'used' => $used, 'limit' => $max],
            ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()],
            "quota:{$subscription->getId()}:{$resource}:".date('Y-m-d'),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param string          $path  DQL path from the alias `x` to the environment
     *
     * @return list<T>
     */
    private function scoped(string $class, string $path, Subscription|Project|Environment $scope, string $where = '1 = 1', bool $pending = false): array
    {
        $in = $pending ? 'IN' : 'NOT IN';
        $gone = "(env.status {$in} (:gone) ".($pending ? 'OR' : 'AND')." pj.status {$in} (:gone))";
        if ($class === Service::class) {
            $gone = $pending ? "(x.status = 'deleting' OR {$gone})" : "(x.status <> 'deleting' AND {$gone})";
        }
        $qb = $this->em->createQueryBuilder()->select('x')->from($class, 'x')->join($path, 'env')->join('env.project', 'pj')->where($where)->andWhere($gone)->setParameter('gone', self::GONE);
        match (true) {
            $scope instanceof Environment => $qb->andWhere('env = :s'),
            $scope instanceof Project => $qb->andWhere('env.project = :s'),
            default => $qb->join('env.project', 'pr')->andWhere('pr.subscription = :s'),
        };

        return $qb->setParameter('s', $scope)->getQuery()->getResult();
    }
}
