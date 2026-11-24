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
    /** limit key => usage resource name (events.md) */
    private const RESOURCES = ['maxServices' => 'services', 'maxDomains' => 'domains', 'maxDatabases' => 'databases', 'maxTemporaryAddresses' => 'temporaryAddresses'];

    public function __construct(private EntityManagerInterface $em, private Events $events)
    {
    }

    /**
     * Services without databases, customer domains, databases (incl. those of catalog services) of everything below the scope.
     *
     * @return array{services: int, domains: int, databases: int, temporaryAddresses: int}
     */
    public function counts(Subscription|Project|Environment $scope): array
    {
        $services = $this->scoped(Service::class, 'x.environment', $scope);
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
            'domains' => count(array_filter($this->scoped(Domain::class, 'x.environment', $scope), static fn (Domain $d) => !$d->isPlatform())),
            'databases' => $databases,
            'temporaryAddresses' => count(array_filter($this->scoped(Domain::class, 'x.environment', $scope), static fn (Domain $d) => $d->isTemporary() && !$d->isAutoIssued())),
        ];
    }

    /** @return array<string, mixed> the API `Usage` object (CPU, memory and disk are not measured yet) */
    public function forApi(Subscription|Project|Environment $scope): array
    {
        $backups = $this->scoped(Backup::class, 'x.environment', $scope, "x.status = 'ready'");
        usort($backups, static fn (Backup $a, Backup $b) => $b->getCreatedAt() <=> $a->getCreatedAt());
        $tested = array_values(array_filter(array_map(static fn (Backup $b) => $b->isRestoreProven() ? $b->getRestoreTestedAt() : null, $backups)));
        $projects = $scope instanceof Subscription ? $this->em->getRepository(Project::class)->count(['subscription' => $scope]) : 1;

        return $this->counts($scope) + [
            'cpuPercent' => null,
            'memoryMB' => 0,
            'diskGB' => 0,
            'projects' => $projects,
            'environments' => $this->environmentCount($scope),
            'lastBackupAt' => Wire::iso(($backups[0] ?? null)?->getCreatedAt()),
            'lastRestoreTestAt' => Wire::iso($tested === [] ? null : max($tested)),
        ];
    }

    /** Environments below the scope that are not being deleted */
    public function environmentCount(Subscription|Project|Environment $scope): int
    {
        if ($scope instanceof Environment) {
            return 1;
        }
        $qb = $this->em->createQueryBuilder()->select('COUNT(e.id)')->from(Environment::class, 'e')->join('e.project', 'p')->where("e.status <> 'deleting'");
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
    private function scoped(string $class, string $path, Subscription|Project|Environment $scope, string $where = '1 = 1'): array
    {
        $qb = $this->em->createQueryBuilder()->select('x')->from($class, 'x')->join($path, 'env')->where($where);
        match (true) {
            $scope instanceof Environment => $qb->andWhere('env = :s'),
            $scope instanceof Project => $qb->andWhere('env.project = :s'),
            default => $qb->join('env.project', 'pr')->andWhere('pr.subscription = :s'),
        };

        return $qb->setParameter('s', $scope)->getQuery()->getResult();
    }
}
