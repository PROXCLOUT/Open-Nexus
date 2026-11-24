<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;

/** A failed provider call, reduced to a code: `billing.key_invalid`, `billing.provider_unreachable`, `billing.provider_not_found`, `billing.provider_error`. */
final class BillingException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }

    public function problem(): ProblemException
    {
        return new ProblemException($this->errorCode === 'billing.key_invalid' ? 422 : 502, $this->errorCode === 'billing.key_invalid' ? 'billing.key_invalid' : 'billing.provider_error', ['reason' => $this->errorCode]);
    }
}
