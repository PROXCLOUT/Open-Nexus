<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Api\ProblemException;
use App\Catalog\Catalog;
use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\Wire;
use App\Entity\Subscription;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** What a subscription uses against its effective limits; raises `limit.exceeded` and `subscription.quota_exceeded`. */
final readonly class Usage
{
    /** limit key => usage resource name (events.md) */
    private const RESOURCES = ['maxServices' => 'services', 'maxDomains' => 'domains', 'maxDatabases' => 'databases'];

    public function __construct(private EntityManagerInterface $em, private Events $events)
    {
    }

    /** @return array{services: int, domains: int, databases: int} services without databases, customer domains, databases (incl. those of catalog services) */
    public function counts(Subscription $subscription): array
    {
        $services = $this->em->getRepository(Service::class)->findBy(['subscription' => $subscription]);
        $databases = 0;
        $plain = 0;
        foreach ($services as $service) {
            if ($service->isDatabase()) {
                ++$databases;
                continue;
            }
            ++$plain;
            $databases += $service->getKind() === 'catalog' ? (int) (Catalog::find($service->getSpec()['catalogId'])['databases'] ?? 0) : 0;
        }

        return [
            'services' => $plain,
            'domains' => $this->em->getRepository(Domain::class)->count(['subscription' => $subscription, 'platform' => false]),
            'databases' => $databases,
        ];
    }

    /** @return array<string, mixed> the API `Usage` object (CPU, memory and disk are not measured yet) */
    public function forApi(Subscription $subscription): array
    {
        $backups = $this->em->getRepository(Backup::class)->findBy(['subscription' => $subscription, 'status' => 'ready'], ['createdAt' => 'DESC']);
        $tested = array_values(array_filter(array_map(static fn (Backup $b) => $b->isRestoreProven() ? $b->getRestoreTestedAt() : null, $backups)));

        return $this->counts($subscription) + [
            'cpuPercent' => null,
            'memoryMB' => 0,
            'diskGB' => 0,
            'lastBackupAt' => Wire::iso(($backups[0] ?? null)?->getCreatedAt()),
            'lastRestoreTestAt' => Wire::iso($tested === [] ? null : max($tested)),
        ];
    }

    /**
     * Refuses to add more than the limit allows.
     *
     * @param string $limit maxServices|maxDomains|maxDatabases
     *
     * @throws ProblemException 409 limit.exceeded
     */
    public function assertRoom(Subscription $subscription, string $limit, int $add = 1): void
    {
        $used = $this->counts($subscription)[self::RESOURCES[$limit]];
        $max = $subscription->effectiveLimits()[$limit];
        if ($used + $add > $max) {
            $this->announce($subscription, $limit, $used, $max);

            throw ProblemException::conflict('limit.exceeded', ['limit' => $limit, 'max' => $max]);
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
}
