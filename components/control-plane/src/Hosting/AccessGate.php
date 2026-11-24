<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Subscription;
use App\Security\Access;

/**
 * Access switches of a subscription (plan `access`, overlaid with the overrides of the subscription): `ssh`, `files`, `terminal`, `cron`.
 * A switched-off area answers customers with 403 `feature.disabled_for_subscription`; operators are never restricted.
 */
final readonly class AccessGate
{
    public function __construct(private Access $access)
    {
    }

    /** @throws ProblemException 403 feature.disabled_for_subscription */
    public function require(Environment|Subscription $scope, string $feature): void
    {
        $this->allows($scope, $feature) || throw new ProblemException(403, 'feature.disabled_for_subscription', ['feature' => $feature]);
    }

    public function allows(Environment|Subscription $scope, string $feature): bool
    {
        if ($this->access->user()->isOperator()) {
            return true;
        }
        $subscription = $scope instanceof Environment ? $scope->getSubscription() : $scope;

        return ($subscription->effectiveAccess()[$feature] ?? true) === true;
    }
}
