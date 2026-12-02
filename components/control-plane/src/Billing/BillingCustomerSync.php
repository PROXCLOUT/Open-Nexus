<?php

declare(strict_types=1);

namespace App\Billing;

use App\Customer\TaxProfile;
use App\Entity\BillingCustomer;
use App\Entity\Customer;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Keeps the provider customer's name, e-mail, address and tax ID equal to the panel's customer profile (the panel is the source of truth; the
 * provider prints these on invoices). Runs as job `billing.sync_customer` so saving a customer never waits for, or fails because of, the provider.
 *
 * Only a customer that already has a provider customer is synced; one created later is created with the profile (BillingService::providerCustomer).
 * The result is kept on the link (`profileSyncState`) and shown in the billing status. Idempotent: it sets the wanted state, whatever it was.
 */
final readonly class BillingCustomerSync
{
    public const JOB = 'billing.sync_customer';
    /** The one tax ID type the panel manages at the provider; ids of other types (added in the provider's portal) are left alone */
    private const TAX_TYPE = 'eu_vat';

    public function __construct(
        private EntityManagerInterface $em,
        private StripeClient $stripe,
        private BillingConfig $config,
        private JobQueue $jobs,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Queues a sync after a profile change. No connector, no provider customer (single-owner mode, never billed): nothing to do.
     *
     * @return bool whether a job was queued
     */
    public function schedule(Customer $customer, string $actor): bool
    {
        $link = $this->config->isEnabled() ? $this->em->find(BillingCustomer::class, $customer->getId()) : null;
        if ($link === null) {
            return false;
        }
        $link->profileSyncState = 'pending';
        $link->profileSyncError = null;
        $this->em->flush();
        $this->jobs->enqueue(self::JOB, $actor, $customer->getName(), ['customerId' => $customer->getId()], $customer, ['type' => 'customer', 'id' => $customer->getId()]);

        return true;
    }

    /** Fields of the provider customer for create and update. Empty strings clear a field at the provider. @return array<string, mixed> */
    public static function fields(Customer $customer): array
    {
        $p = $customer->profile();

        return [
            'email' => $p['billingEmail'] ?? $customer->getContactEmail(),
            'name' => $p['companyName'] ?? $customer->getName(),
            'preferred_locales' => [$customer->getLocale()],
            'address' => [
                'line1' => $p['addressLine1'] ?? '', 'line2' => $p['addressLine2'] ?? '', 'postal_code' => $p['postalCode'] ?? '',
                'city' => $p['city'] ?? '', 'state' => $p['region'] ?? '', 'country' => $p['country'] ?? '',
            ],
        ];
    }

    /** The tax ID as the provider wants it, or `null` when it is not an EU/XI number (free text stays in the panel only). */
    public static function taxValue(Customer $customer): ?string
    {
        $vat = $customer->profile()['vatId'];

        return $vat !== null && TaxProfile::isEuVat($vat) ? $vat : null;
    }

    /**
     * @throws BillingException when the provider fails; the state `failed` and the code are saved first
     */
    public function sync(Customer $customer): void
    {
        $link = $this->em->find(BillingCustomer::class, $customer->getId());
        if ($link === null || !$this->config->isEnabled()) {
            return;
        }
        try {
            $this->stripe->post('/v1/customers/'.$link->providerCustomerId, self::fields($customer));
            $this->replaceTaxId($link, self::taxValue($customer));
        } catch (BillingException $e) {
            $link->profileSyncState = 'failed';
            $link->profileSyncError = $e->errorCode;
            $this->em->flush();

            throw $e;
        }
        $link->profileSyncState = 'ok';
        $link->profileSyncError = null;
        $link->profileSyncedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->em->flush();
    }

    /** Makes the provider's `eu_vat` ids exactly `[$wanted]` (or none): deletes others, adds the wanted one when missing. */
    private function replaceTaxId(BillingCustomer $link, ?string $wanted): void
    {
        $base = '/v1/customers/'.$link->providerCustomerId.'/tax_ids';
        $present = false;
        foreach ($this->stripe->get($base, ['limit' => 100])['data'] ?? [] as $id) {
            if (($id['type'] ?? null) !== self::TAX_TYPE) {
                continue;
            }
            if ($wanted !== null && ($id['value'] ?? null) === $wanted) {
                $present = true;
                continue;
            }
            $this->stripe->delete($base.'/'.$id['id']);
        }
        $wanted === null || $present || $this->stripe->post($base, ['type' => self::TAX_TYPE, 'value' => $wanted]);
    }
}
