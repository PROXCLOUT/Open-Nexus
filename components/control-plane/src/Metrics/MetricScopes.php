<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Resolves `scope` + `id` of a metric request and enforces the scope-dependent capability (contracts/metrics.md "Berechtigung"):
 * node `system.read` (operators), subscription `subscription.read`, project/environment `project.read`, service `service.read`.
 * Hidden resources are 404, visible ones without the capability 403 (`Access`).
 */
final readonly class MetricScopes
{
    private const MB = 1048576;
    private const GB = 1073741824;

    public function __construct(private EntityManagerInterface $em, private Access $access, private MetricSampler $sampler)
    {
    }

    /** @throws ProblemException */
    public function resolve(string $scope, string $id): MetricTarget
    {
        return match ($scope) {
            'node' => $this->node($id),
            'subscription' => $this->subscription($this->access->load(Subscription::class, $id, 'subscription.read')),
            'project' => $this->project($this->access->load(Project::class, $id, 'project.read')),
            'environment' => $this->environment($this->access->load(Environment::class, $id, 'project.read')),
            'service' => $this->service($this->access->load(Service::class, $id, 'service.read')),
            default => throw ProblemException::invalid('scope', 'unknown'),
        };
    }

    /**
     * The scope of a live stream without `ids`: operators see all nodes, everybody else all subscriptions they may see.
     *
     * @return list<MetricTarget>
     */
    public function defaults(?string $scope, User $user): array
    {
        $operator = $user->grants()->operator;
        $scope ??= $operator ? 'node' : 'subscription';
        if ($scope === 'node') {
            $this->access->require(null, 'system.read');

            return array_map($this->nodeTarget(...), $this->em->getRepository(Node::class)->findBy([], ['name' => 'ASC']));
        }
        if ($scope !== 'subscription') {
            throw ProblemException::invalid('ids', 'required');
        }
        $qb = $this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's')->orderBy('s.name');

        return array_map($this->subscription(...), Visibility::subscriptions($qb, 's', $user)->getQuery()->getResult());
    }

    private function node(string $id): MetricTarget
    {
        $this->access->require(null, 'system.read');
        $node = $this->em->find(Node::class, $id) ?? throw ProblemException::notFound('node.not_found');

        return $this->nodeTarget($node);
    }

    private function nodeTarget(Node $node): MetricTarget
    {
        $info = $node->toArray(0);
        $totals = $this->sampler->totals($node);
        $limits = array_filter([
            'cpu' => isset($info['cpuCount']) ? $info['cpuCount'] * 100.0 : null,
            'memory' => isset($info['memoryTotalMB']) ? $info['memoryTotalMB'] * (float) self::MB : ($totals['memoryTotalBytes'] ?? null),
            'disk' => $totals['diskTotalBytes'] ?? null,
        ], static fn ($v) => $v !== null);

        return new MetricTarget('node', $node->getId(), $node->getName(), 'node', [$node->getId()], array_map('floatval', $limits));
    }

    private function subscription(Subscription $subscription): MetricTarget
    {
        $ids = $this->em->createQuery('SELECT e.id FROM '.Environment::class.' e JOIN e.project p WHERE IDENTITY(p.subscription) = :id')->setParameter('id', $subscription->getId())->getSingleColumnResult();

        return new MetricTarget('subscription', $subscription->getId(), $subscription->getName(), 'environment', $ids, self::limits($subscription->effectiveLimits()));
    }

    private function project(Project $project): MetricTarget
    {
        $ids = $this->em->createQuery('SELECT e.id FROM '.Environment::class.' e WHERE IDENTITY(e.project) = :id')->setParameter('id', $project->getId())->getSingleColumnResult();

        return new MetricTarget('project', $project->getId(), $project->getName(), 'environment', $ids, self::limits($project->effectiveLimits()));
    }

    private function environment(Environment $environment): MetricTarget
    {
        return new MetricTarget('environment', $environment->getId(), $environment->getName(), 'environment', [$environment->getId()], self::limits($environment->cellLimits()));
    }

    private function service(Service $service): MetricTarget
    {
        return new MetricTarget('service', $service->getId(), $service->getName(), 'service', [$service->getId()]);
    }

    /**
     * @param array<string, int|float> $limits
     *
     * @return array<string, float>
     */
    private static function limits(array $limits): array
    {
        return [
            'cpu' => (float) $limits['cpu'] * 100,
            'memory' => (float) $limits['memoryMB'] * self::MB,
            'disk' => (float) $limits['diskGB'] * self::GB,
        ];
    }
}
