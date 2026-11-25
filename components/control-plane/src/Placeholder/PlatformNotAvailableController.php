<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Platform areas that come later: self-service signup (Beta, backlog B1).
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is enforced first by `CapabilityListener`; public operations answer without sign-in.
 */
final class PlatformNotAvailableController
{
    #[Op('GET', '/signup/plans', 'listSignupPlans', 'public')]
    #[Op('POST', '/signup', 'startSignup', 'public')]
    #[Op('POST', '/signup/verify', 'verifySignup', 'public')]
    #[Op('GET', '/signup/{signupToken}', 'getSignupStatus', 'public')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
