<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\ServicePlan;
use App\Entity\StoreItem;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Price and entitlements of a Store entry (not versioned): `free`, or `paid` with a price and the groups it is free for (everyone, service
 * plans, customers, subscriptions). Operators never pay.
 */
final readonly class StoreEntitlements
{
    public const INTERVALS = ['once', 'monthly', 'yearly'];
    private const MAX_IDS = 200;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** Plan step that names the price: `plan.store_charge_once|monthly|yearly` (`name`, `price`). @param array{amount: int, currency: string, interval: string} $due @return array{string, array<string, string>} */
    public static function chargeStep(string $name, array $due): array
    {
        return ['plan.store_charge_'.$due['interval'], ['name' => $name, 'price' => number_format($due['amount'] / 100, 2, ',', '.').' '.strtoupper($due['currency'])]];
    }

    /** @return array<string, mixed> normalized pricing (`free` when none is set) */
    public static function normalize(?array $pricing): array
    {
        if ($pricing === null || ($pricing['type'] ?? 'free') !== 'paid') {
            return ['type' => 'free', 'price' => null, 'providerPriceId' => null, 'freeFor' => self::emptyFreeFor()];
        }

        return [
            'type' => 'paid', 'price' => $pricing['price'], 'providerPriceId' => $pricing['providerPriceId'] ?? null,
            'freeFor' => ($pricing['freeFor'] ?? []) + self::emptyFreeFor(),
        ];
    }

    /** @return array{everyone: bool, planIds: list<string>, customerIds: list<string>, subscriptionIds: list<string>} */
    private static function emptyFreeFor(): array
    {
        return ['everyone' => false, 'planIds' => [], 'customerIds' => [], 'subscriptionIds' => []];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProblemException 422 validation.failed
     */
    public function parse(Body $b, ?array $current = null): array
    {
        $in = $b->object('pricing');
        $type = $in['type'] ?? null;
        in_array($type, ['free', 'paid'], true) || throw ProblemException::invalid('pricing.type', 'free or paid');
        if ($type === 'free') {
            return self::normalize(null);
        }
        $price = is_array($in['price'] ?? null) ? $in['price'] : [];
        $amount = $price['amount'] ?? null;
        is_int($amount) && $amount > 0 && $amount <= 99_999_999 || throw ProblemException::invalid('pricing.price.amount', 'positive integer in the smallest currency unit');
        $currency = $price['currency'] ?? null;
        is_string($currency) && preg_match('/^[a-z]{3}$/', $currency) === 1 || throw ProblemException::invalid('pricing.price.currency', 'three lower case letters');
        $interval = $price['interval'] ?? null;
        in_array($interval, self::INTERVALS, true) || throw ProblemException::invalid('pricing.price.interval', 'one of: '.implode(', ', self::INTERVALS));
        $linked = $in['providerPriceId'] ?? null;
        $linked === null || $linked === '' || is_string($linked) && preg_match('/^price_[A-Za-z0-9]{6,}$/', $linked) === 1 || throw ProblemException::invalid('pricing.providerPriceId', 'price_…');
        $linked = $linked === '' ? null : $linked;
        $new = ['amount' => $amount, 'currency' => $currency, 'interval' => $interval];
        // a price created on demand belongs to the amount it was created for: a changed price needs a new one
        if ($linked === null && ($current['providerPriceId'] ?? null) !== null && ($current['price'] ?? null) === $new && !array_key_exists('providerPriceId', $in)) {
            $linked = $current['providerPriceId'];
        }
        $free = is_array($in['freeFor'] ?? null) ? $in['freeFor'] : [];

        return [
            'type' => 'paid', 'price' => $new, 'providerPriceId' => $linked,
            'freeFor' => [
                'everyone' => ($free['everyone'] ?? false) === true,
                'planIds' => $this->ids($free, 'planIds', ServicePlan::class),
                'customerIds' => $this->ids($free, 'customerIds', Customer::class),
                'subscriptionIds' => $this->ids($free, 'subscriptionIds', Subscription::class),
            ],
        ];
    }

    /** @param array<string, mixed> $free @param class-string $class @return list<string> */
    private function ids(array $free, string $key, string $class): array
    {
        $list = $free[$key] ?? [];
        is_array($list) && count($list) <= self::MAX_IDS || throw ProblemException::invalid('pricing.freeFor.'.$key, 'list of ids');
        $out = [];
        foreach ($list as $id) {
            is_string($id) && $this->em->find($class, $id) !== null || throw ProblemException::invalid('pricing.freeFor.'.$key, 'known ids');
            $out[$id] = $id;
        }

        return array_values($out);
    }

    /** Why the subscription needs no payment: everyone | plan | customer | subscription | operator | free; null = payment due. */
    public function freeReason(StoreItem $item, Subscription $subscription, ?User $user): ?string
    {
        $p = self::normalize($item->getPricing());

        return match (true) {
            $p['type'] === 'free' => 'free',
            $user?->operatorCan('store.manage') === true => 'operator',
            $p['freeFor']['everyone'] => 'everyone',
            in_array($subscription->getPlan()->getId(), $p['freeFor']['planIds'], true) => 'plan',
            in_array($subscription->customerId(), $p['freeFor']['customerIds'], true) => 'customer',
            in_array($subscription->getId(), $p['freeFor']['subscriptionIds'], true) => 'subscription',
            default => null,
        };
    }

    /** @return array{amount: int, currency: string, interval: string}|null the price to pay, null when nothing is due */
    public function due(StoreItem $item, Subscription $subscription, ?User $user): ?array
    {
        return $this->freeReason($item, $subscription, $user) === null ? self::normalize($item->getPricing())['price'] : null;
    }

    /** Operator view with the groups the entry is free for. @return array<string, mixed> `StoreItemPricing` */
    public function adminView(StoreItem $item): array
    {
        return self::normalize($item->getPricing());
    }

    /**
     * What the customer Store shows (`StoreItemPricing`, without the groups): `free` is true when it costs nothing for this user (any of their
     * subscriptions is entitled), `freeReason` says why.
     *
     * @return array<string, mixed>
     */
    public function listing(StoreItem $item, ?User $user): array
    {
        $p = self::normalize($item->getPricing());
        $reason = $p['type'] === 'free' ? 'free' : null;
        if ($reason === null && $user !== null) {
            if ($user->operatorCan('store.manage')) {
                $reason = 'operator';
            } elseif ($p['freeFor']['everyone']) {
                $reason = 'everyone';
            } else {
                $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's'), 's', $user);
                foreach ($qb->getQuery()->getResult() as $subscription) {
                    if (($reason = $this->freeReason($item, $subscription, $user)) !== null) {
                        break;
                    }
                }
            }
        }
        $price = $p['price'];

        return [
            'type' => $p['type'], 'amount' => $price['amount'] ?? null, 'currency' => $price['currency'] ?? null, 'interval' => $price['interval'] ?? null,
            'free' => $reason !== null, 'freeReason' => $reason === 'free' ? null : $reason,
        ];
    }
}
