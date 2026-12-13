<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Subscription;
use App\Security\Access;
use App\System\Settings\SettingsEngine;

/**
 * Access switches of a subscription (plan `access`, overlaid with the overrides of the subscription): `ssh`, `files`, `terminal`, `cron`.
 * A switched-off area answers customers with 403 `feature.disabled_for_subscription`; operators are never restricted.
 *
 * `privateGit` (ADR-0031) has a second gate that nobody passes: the admin setting `security.privateGit.enabled`. With it off, private repositories
 * are refused for everybody, operators included (403 `private_git.disabled`).
 */
final readonly class AccessGate
{
    public function __construct(private Access $access, private SettingsEngine $settings)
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

    /** The admin setting "Private Git-Repos erlauben" (default off). */
    public function privateGitEnabled(): bool
    {
        return $this->settings->value('security', 'privateGit.enabled') === true;
    }

    /** Admin setting AND (operator OR the switch `privateGit` of the subscription). */
    public function allowsPrivateGit(Environment|Subscription $scope): bool
    {
        return $this->privateGitEnabled() && $this->allows($scope, 'privateGit');
    }

    /** @throws ProblemException 403 private_git.disabled (admin setting off, for everybody) or feature.disabled_for_subscription */
    public function requirePrivateGit(Environment|Subscription $scope): void
    {
        $this->privateGitEnabled() || throw new ProblemException(403, 'private_git.disabled');
        $this->require($scope, 'privateGit');
    }
}
