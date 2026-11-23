<?php

declare(strict_types=1);

namespace App\Project;

use App\Api\ProblemException;
use App\Entity\Environment;

/** Guards that tell whether an environment can take work now. */
final class Environments
{
    /**
     * @param bool $allowSuspended backups and restores also work on suspended environments (the cell exists)
     *
     * @throws ProblemException 409 subscription.suspended|environment.not_ready
     */
    public static function assertUsable(Environment $environment, bool $allowSuspended = false): void
    {
        if ($environment->isActive() || $allowSuspended && $environment->getStatus() === 'suspended') {
            return;
        }
        throw ProblemException::conflict($environment->getSubscription()->isSuspended() || $environment->getProject()->isSuspended() ? 'subscription.suspended' : 'environment.not_ready');
    }
}
