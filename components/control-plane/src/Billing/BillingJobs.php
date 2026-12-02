<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `billing.sync_prices` (reads the prices from the provider), `billing.reconcile` (reads every linked subscription) and `billing.sync_customer`
 * (sends the customer's address and tax ID to the provider). All are idempotent.
 */
final readonly class BillingJobs implements JobAction
{
    public function __construct(private BillingPrices $prices, private BillingDunning $dunning, private BillingCustomerSync $customers, private EntityManagerInterface $em)
    {
    }

    public static function types(): array
    {
        return ['billing.sync_prices', 'billing.reconcile', BillingCustomerSync::JOB];
    }

    public function run(Job $job): ?array
    {
        try {
            return match ($job->getType()) {
                'billing.sync_prices' => ['changed' => $this->prices->sync()],
                BillingCustomerSync::JOB => $this->syncCustomer($job),
                default => $this->dunning->reconcile(),
            };
        } catch (BillingException $e) {
            throw new JobFailure($e->errorCode);
        } catch (ProblemException $e) {
            throw new JobFailure($e->errorCode);
        }
    }

    public function failed(Job $job): void
    {
    }

    /** @return array<string, mixed>|null */
    private function syncCustomer(Job $job): ?array
    {
        $customer = $this->em->find(Customer::class, $job->getPayload()['customerId'] ?? '') ?? throw new JobFailure('customer.not_found');
        $this->customers->sync($customer);

        return null;
    }
}
