<?php

declare(strict_types=1);

namespace App\System;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Isolation;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\System\Settings\SettingsEngine;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Single-owner mode ("Einzelbetrieb", settings `general.singleOwnerMode`): a server without customers. While on, customers, subscriptions,
 * service plans, billing and store prices are hidden; the panel uses ONE internal owner customer with ONE unlimited internal subscription
 * (created idempotently, never billed). Creating customers/subscriptions/plans and billing actions answer `409 system.single_owner_mode`
 * (reads stay open). Switching off restores everything: the internal customer is a normal customer "Eigene Projekte".
 */
final class SingleOwner
{
    public const STORE_KEY = 'system.single_owner';
    public const OWNER_NAME = 'Eigene Projekte';
    private const PLAN_NAME = 'Eigene Projekte (intern)';
    /** The ceiling of the internal plan: practically unlimited, the capacity of the server is what really limits (projects get modest defaults, see `defaultOverrides`) */
    private const UNLIMITED = [
        'cpu' => 1024, 'memoryMB' => 4194304, 'diskGB' => 1048576, 'maxServices' => 100000, 'maxDomains' => 100000, 'maxDatabases' => 100000, 'backupRetentionDays' => 365,
        'maxProjects' => 100000, 'maxEnvironmentsPerProject' => 1000, 'buildCpu' => 1024, 'buildMemoryMB' => 4194304, 'buildDiskGB' => 1048576, 'buildTimeoutMinutes' => 1440,
        'maxTemporaryAddresses' => 100000, 'maxCronJobs' => 100000, 'maxPublicPorts' => 100000,
    ];
    /** What a new project gets when the request names no limits (the ceiling is unlimited, the node must have room for it) */
    private const PROJECT_DEFAULTS = ['cpu' => 2, 'memoryMB' => 2048, 'diskGB' => 20, 'buildCpu' => 2, 'buildMemoryMB' => 2048, 'buildDiskGB' => 10];

    public function __construct(private readonly SettingsEngine $settings, private readonly Settings $store, private readonly EntityManagerInterface $em)
    {
    }

    public function enabled(): bool
    {
        return $this->settings->value('general', 'singleOwnerMode') === true;
    }

    /** @throws ProblemException 409 system.single_owner_mode */
    public function forbidWhenOn(string $action): void
    {
        $this->enabled() && throw ProblemException::conflict('system.single_owner_mode', ['action' => $action]);
    }

    /** @return array{customerId?: string, planId?: string, subscriptionId?: string} */
    public function state(): array
    {
        try {
            return $this->store->getJson(self::STORE_KEY) ?? [];
        } catch (\JsonException) {
            return [];
        }
    }

    public function ownerCustomerId(): ?string
    {
        return $this->state()['customerId'] ?? null;
    }

    /** @return list<array{customerId: string, name: string, subscriptions: int}> customers (not the internal one) with active subscriptions */
    public function blockers(): array
    {
        $own = $this->ownerCustomerId();
        $rows = $this->em->createQuery(
            'SELECT c.id AS id, c.name AS name, COUNT(s.id) AS n FROM '.Subscription::class.' s JOIN s.customer c WHERE s.status NOT IN (:gone) GROUP BY c.id, c.name ORDER BY c.name',
        )->setParameter('gone', ['deleting', 'error'])->getArrayResult();

        return array_values(array_map(
            static fn (array $r) => ['customerId' => (string) $r['id'], 'name' => (string) $r['name'], 'subscriptions' => (int) $r['n']],
            array_filter($rows, static fn (array $r) => $r['id'] !== $own),
        ));
    }

    /** @return array<string, mixed> `SingleOwnerStatus` */
    public function status(): array
    {
        $state = $this->state();

        return ['enabled' => $this->enabled(), 'ownerCustomerId' => $state['customerId'] ?? null, 'subscriptionId' => $state['subscriptionId'] ?? null, 'blockers' => $this->blockers()];
    }

    /** @throws ProblemException 409 system.single_owner_blocked */
    public function assertCanEnable(): void
    {
        $blockers = $this->blockers();
        $blockers === [] || throw ProblemException::conflict('system.single_owner_blocked', [
            'count' => count($blockers),
            'customers' => implode(', ', array_map(static fn (array $b) => "{$b['name']} ({$b['subscriptions']})", $blockers)),
        ]);
    }

    /** Creates the internal owner customer, plan and subscription once (idempotent); returns the subscription. */
    public function ensureInternal(User|string $actor): Subscription
    {
        $state = $this->state();
        $customer = isset($state['customerId']) ? $this->em->find(Customer::class, $state['customerId']) : null;
        if ($customer === null) {
            $email = $actor instanceof User ? $actor->getEmail() : 'owner@localhost';
            $customer = new Customer(self::OWNER_NAME, 'company', $email);
            $this->em->persist($customer);
        }
        $plan = isset($state['planId']) ? $this->em->find(ServicePlan::class, $state['planId']) : null;
        if ($plan === null) {
            $plan = $this->em->getRepository(ServicePlan::class)->findOneBy(['name' => self::PLAN_NAME]) ?? new ServicePlan(self::PLAN_NAME, self::UNLIMITED, Isolation::Standard, false, 'Interner Plan des Einzelbetriebs: unbegrenzt, nie abgerechnet. Es gelten nur die Grenzen des Servers.');
            $this->em->persist($plan);
        }
        $subscription = isset($state['subscriptionId']) ? $this->em->find(Subscription::class, $state['subscriptionId']) : null;
        if ($subscription === null) {
            $subscription = new Subscription($customer, $plan, self::OWNER_NAME, Isolation::Standard);
            $this->em->persist($subscription);
        }
        $subscription->isActive() || $subscription->isSuspended() || $subscription->setStatus('active');
        $customer->isSuspended() && $customer->setSuspended(false);
        $subscription->isSuspended() && $subscription->resume();
        $this->em->flush();
        $this->store->setJson(self::STORE_KEY, ['customerId' => $customer->getId(), 'planId' => $plan->getId(), 'subscriptionId' => $subscription->getId()]);

        return $subscription;
    }

    /** The subscription for direct project creation; 409 `system.single_owner_mode_off` while the mode is off. */
    public function subscription(User|string $actor): Subscription
    {
        $this->enabled() || throw ProblemException::conflict('system.single_owner_mode_off');

        return $this->ensureInternal($actor);
    }

    /**
     * @param array<string, int|float|null> $overrides
     *
     * @return array<string, int|float|null> the requested overrides, with modest defaults for what is not named
     */
    public function defaultOverrides(array $overrides): array
    {
        return $overrides + self::PROJECT_DEFAULTS;
    }
}
