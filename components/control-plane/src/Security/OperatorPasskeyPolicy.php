<?php

declare(strict_types=1);

namespace App\Security;

use App\Auth\Authentication;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Operators must hold a passkey (HP-10): after the first password sign-in an operator without one may do nothing but enrol one
 * (`OperatorPasskeyGate`). Operators who already have a passkey are not affected, so nobody is locked out: the enrolment itself stays reachable.
 * Switched off only by the environment (`NEXUS_OPERATOR_PASSKEY_REQUIRED=0`, the dev stack with its fake backend and the tests); on by default.
 */
final readonly class OperatorPasskeyPolicy
{
    /** The operations an operator without a passkey may still call: read the profile, confirm with the password (re-authentication), enrol a passkey, sign out */
    public const ALLOWED = ['getMe', 'logout', 'getPasskeyRegistrationOptions', 'registerPasskey', 'listPasskeys', 'getMfaStatus', 'reauth', 'getReauthPasskeyOptions'];

    public function __construct(
        private Authentication $auth,
        #[Autowire('%env(bool:NEXUS_OPERATOR_PASSKEY_REQUIRED)%')]
        private bool $required,
    ) {
    }

    public function required(): bool
    {
        return $this->required;
    }

    /** The user is an operator and has no passkey yet: the enrolment comes before everything else */
    public function enrolmentPending(User $user): bool
    {
        return $this->required && $user->isOperator() && $this->auth->passkeys($user) === [];
    }
}
