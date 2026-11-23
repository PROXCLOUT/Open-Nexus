<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\Environment;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Metrics\MetricCatalog;
use App\Metrics\MetricStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the current value of a metric for an alert rule from the metric store (`Metrics\MetricStore`, same data as `Metrics\MetricQuery`).
 * The evaluation runs without a user, so access was decided when the rule was saved (`MetricScopes::resolve` there, with the user's rights).
 */
final readonly class AlertTargets
{
    /** A value older than this is "no measurement" (as for the live displays) */
    private const STALE_SECONDS = 180;

    public function __construct(private EntityManagerInterface $em, private MetricStore $store)
    {
    }

    /** @return array{int, float}|null newest value and its time, or null without a measurement */
    public function latest(string $scope, string $id, string $metric, int $now): ?array
    {
        [$storeScope, $targets] = $this->targets($scope, $id) ?? [null, []];
        if ($storeScope === null || $targets === [] || !MetricCatalog::supports($metric, $scope)) {
            return null;
        }

        return $this->store->latest($storeScope, $targets, $metric, $now - self::STALE_SECONDS);
    }

    /** The subscription a scope belongs to (null for nodes) and its display name; null when the thing is gone. @return array{?string, string}|null */
    public function owner(string $scope, string $id): ?array
    {
        $entity = match ($scope) {
            'node' => $this->em->find(Node::class, $id),
            'subscription' => $this->em->find(Subscription::class, $id),
            'project' => $this->em->find(Project::class, $id),
            'environment' => $this->em->find(Environment::class, $id),
            'service' => $this->em->find(Service::class, $id),
            default => null,
        };

        return match (true) {
            $entity === null => null,
            $entity instanceof Node => [null, $entity->getName()],
            default => [$entity->subscriptionId(), $entity->getName()],
        };
    }

    /** @return array{string, list<string>}|null store scope and ids */
    private function targets(string $scope, string $id): ?array
    {
        return match ($scope) {
            'node' => ['node', [$id]],
            'environment' => ['environment', [$id]],
            'service' => ['service', [$id]],
            'project' => ['environment', $this->em->createQuery('SELECT e.id FROM '.Environment::class.' e WHERE IDENTITY(e.project) = :id')->setParameter('id', $id)->getSingleColumnResult()],
            'subscription' => ['environment', $this->em->createQuery('SELECT e.id FROM '.Environment::class.' e JOIN e.project p WHERE IDENTITY(p.subscription) = :id')->setParameter('id', $id)->getSingleColumnResult()],
            default => null,
        };
    }
}
