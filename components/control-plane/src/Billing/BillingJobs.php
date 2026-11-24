<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;

/** `billing.sync_prices` (reads the prices from the provider) and `billing.reconcile` (reads every linked subscription). Both are idempotent. */
final readonly class BillingJobs implements JobAction
{
    public function __construct(private BillingPrices $prices, private BillingDunning $dunning)
    {
    }

    public static function types(): array
    {
        return ['billing.sync_prices', 'billing.reconcile'];
    }

    public function run(Job $job): ?array
    {
        try {
            return $job->getType() === 'billing.sync_prices' ? ['changed' => $this->prices->sync()] : $this->dunning->reconcile();
        } catch (BillingException $e) {
            throw new JobFailure($e->errorCode);
        } catch (ProblemException $e) {
            throw new JobFailure($e->errorCode);
        }
    }

    public function failed(Job $job): void
    {
    }
}
