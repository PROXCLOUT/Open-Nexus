<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Entity\BillingPrice;
use App\Entity\ServicePlan;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Service plan <-> provider price: linking existing prices, creating product and price at the provider, and the check that a price is usable. */
final readonly class BillingPrices
{
    public function __construct(private EntityManagerInterface $em, private StripeClient $stripe, private BillingConfig $config, private ClockInterface $clock)
    {
    }

    /** @return list<array<string, mixed>> one entry per plan */
    public function all(): array
    {
        $rows = [];
        foreach ($this->em->getRepository(BillingPrice::class)->findAll() as $price) {
            $rows[$price->planId][] = $price;
        }
        $items = [];
        foreach ($this->em->getRepository(ServicePlan::class)->findBy([], ['name' => 'ASC']) as $plan) {
            $items[] = $this->view($plan, $rows[$plan->getId()] ?? []);
        }

        return $items;
    }

    /**
     * Replaces the prices of a plan. An entry has either a `providerPriceId` (link) or an `amount` (create product and price at the provider).
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return array<string, mixed>
     *
     * @throws ProblemException 422 billing.price_not_found | billing.price_currency_mismatch | validation.failed, 502 billing.provider_error
     */
    public function set(ServicePlan $plan, array $entries): array
    {
        $this->config->requireEnabled();
        $seen = [];
        $prepared = [];
        foreach ($entries as $entry) {
            $interval = $entry['interval'] ?? null;
            in_array($interval, ['month', 'year'], true) || throw ProblemException::invalid('prices.interval', 'month or year');
            isset($seen[$interval]) && throw ProblemException::invalid('prices.interval', 'unique');
            $seen[$interval] = true;
            $trial = (int) ($entry['trialDays'] ?? 0);
            $trial >= 0 && $trial <= 90 || throw ProblemException::invalid('prices.trialDays', '0-90');
            $id = $entry['providerPriceId'] ?? null;
            $amount = $entry['amount'] ?? null;
            if ($id === null || $id === '') {
                is_int($amount) && $amount > 0 && $amount <= 99_999_999 || throw ProblemException::invalid('prices.providerPriceId', 'providerPriceId or amount required');
                $id = null;
            } else {
                is_string($id) && preg_match('/^price_[A-Za-z0-9]{6,}$/', $id) === 1 || throw ProblemException::invalid('prices.providerPriceId', 'price_…');
            }
            $prepared[$interval] = [$id, $amount, $trial];
        }
        try {
            $product = null;
            foreach ($prepared as $interval => [$id, $amount, $trial]) {
                $existing = $this->em->getRepository(BillingPrice::class)->findOneBy(['planId' => $plan->getId(), 'interval' => $interval]);
                $product ??= $existing?->providerProductId;
                if ($id === null) {
                    $product ??= $this->product($plan);
                    $id = $this->createPrice($plan, $product, $interval, (int) $amount);
                }
                $remote = $this->stripe->get('/v1/prices/'.$id);
                $status = $this->statusOf($remote, $interval);
                if ($status !== 'ok') {
                    throw new ProblemException(422, $status === 'currency_mismatch' ? 'billing.price_currency_mismatch' : 'billing.price_not_found', ['reason' => $status]);
                }
                $row = $existing ?? new BillingPrice($plan->getId(), $interval, $id);
                $row->providerPriceId = $id;
                $row->providerProductId = is_string($remote['product'] ?? null) ? $remote['product'] : $product;
                $row->trialDays = $trial;
                $this->fill($row, $remote, $status);
                $existing === null && $this->em->persist($row);
            }
        } catch (BillingException $e) {
            throw $e->errorCode === 'billing.provider_not_found' ? new ProblemException(422, 'billing.price_not_found') : $e->problem();
        }
        foreach ($this->em->getRepository(BillingPrice::class)->findBy(['planId' => $plan->getId()]) as $row) {
            isset($seen[$row->interval]) || $this->em->remove($row);
        }
        $this->em->flush();

        return $this->view($plan, $this->em->getRepository(BillingPrice::class)->findBy(['planId' => $plan->getId()]));
    }

    /** Reads every linked price from the provider and updates status and amount; creates nothing at the provider. @return int rows whose status changed */
    public function sync(): int
    {
        $changed = 0;
        foreach ($this->em->getRepository(BillingPrice::class)->findAll() as $row) {
            $before = $row->status;
            try {
                $this->fill($row, $remote = $this->stripe->get('/v1/prices/'.$row->providerPriceId), $this->statusOf($remote, $row->interval));
            } catch (BillingException $e) {
                if ($e->errorCode !== 'billing.provider_not_found') {
                    throw $e;
                }
                $row->status = 'missing';
                $row->syncedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
            }
            $changed += $before !== $row->status ? 1 : 0;
        }
        $this->em->flush();

        return $changed;
    }

    /** All prices become `missing` (mode switch test/live: prices are separate per mode) */
    public function reset(): void
    {
        foreach ($this->em->getRepository(BillingPrice::class)->findAll() as $row) {
            $row->status = 'missing';
            $row->amount = null;
            $row->syncedAt = null;
        }
        $this->em->flush();
    }

    public function find(string $planId, string $interval): ?BillingPrice
    {
        return $this->em->getRepository(BillingPrice::class)->findOneBy(['planId' => $planId, 'interval' => $interval]);
    }

    /** @param array<string, mixed> $remote */
    private function statusOf(array $remote, string $interval): string
    {
        return match (true) {
            ($remote['active'] ?? false) !== true => 'archived',
            !isset($remote['recurring']['interval']) || $remote['recurring']['interval'] !== $interval || (int) ($remote['recurring']['interval_count'] ?? 1) !== 1 => 'not_recurring',
            strtolower((string) ($remote['currency'] ?? '')) !== $this->config->get('currency') => 'currency_mismatch',
            default => 'ok',
        };
    }

    /** @param array<string, mixed> $remote */
    private function fill(BillingPrice $row, array $remote, string $status): void
    {
        $row->status = $status;
        $row->amount = isset($remote['unit_amount']) ? (int) $remote['unit_amount'] : null;
        $row->currency = isset($remote['currency']) ? strtolower((string) $remote['currency']) : null;
        $row->syncedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
    }

    private function product(ServicePlan $plan): string
    {
        $product = $this->stripe->post('/v1/products', ['name' => mb_substr($plan->getName(), 0, 250), 'metadata' => ['nexus_plan_id' => $plan->getId()]], 'nexus-product-'.$plan->getId());

        return (string) $product['id'];
    }

    private function createPrice(ServicePlan $plan, string $product, string $interval, int $amount): string
    {
        $price = $this->stripe->post('/v1/prices', [
            'product' => $product,
            'currency' => $this->config->get('currency'),
            'unit_amount' => $amount,
            'recurring' => ['interval' => $interval],
            'tax_behavior' => $this->config->get('pricesIncludeTax') ? 'inclusive' : 'exclusive',
            'metadata' => ['nexus_plan_id' => $plan->getId()],
        ], 'nexus-price-'.$plan->getId().'-'.$interval.'-'.$amount.'-'.$this->config->get('currency').'-'.$this->config->get('mode'));

        return (string) $price['id'];
    }

    /**
     * @param list<BillingPrice> $rows
     *
     * @return array<string, mixed>
     */
    private function view(ServicePlan $plan, array $rows): array
    {
        usort($rows, static fn (BillingPrice $a, BillingPrice $b) => $a->interval <=> $b->interval);

        return [
            'planId' => $plan->getId(),
            'planName' => $plan->getName(),
            'prices' => array_map(static fn (BillingPrice $p) => [
                'interval' => $p->interval, 'providerPriceId' => $p->providerPriceId, 'amount' => $p->amount, 'currency' => $p->currency, 'trialDays' => $p->trialDays,
                'status' => $p->status, 'syncedAt' => $p->syncedAt?->format('Y-m-d\TH:i:s\Z'),
            ], $rows),
        ];
    }
}
