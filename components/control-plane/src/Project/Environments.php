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
        throw $environment->getSubscription()->isSuspended() || $environment->getProject()->isSuspended() ? ProblemException::conflict('subscription.suspended') : self::notReady($environment);
    }

    /** 409 `environment.not_ready` with the status, so the UI can say what is going on (deleted, being built, suspended …) */
    public static function notReady(Environment $environment): ProblemException
    {
        return ProblemException::conflict('environment.not_ready', ['status' => $environment->getStatus()]);
    }
}
