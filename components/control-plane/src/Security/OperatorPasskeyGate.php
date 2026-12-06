<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemException;
use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The server-side half of the mandatory operator passkey (HP-10): while an operator has no passkey, every operation except
 * `OperatorPasskeyPolicy::ALLOWED` answers `403 auth.passkey_enrolment_required`, for sessions and API tokens alike. Runs before the capability check.
 */
#[AsEventListener(priority: 10)]
final readonly class OperatorPasskeyGate
{
    public function __construct(private TokenStorageInterface $tokens, private OperatorPasskeyPolicy $policy)
    {
    }

    public function __invoke(ControllerEvent $event): void
    {
        if (!$this->policy->required()) {
            return;
        }
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof User || in_array((string) $event->getRequest()->attributes->get('_route'), OperatorPasskeyPolicy::ALLOWED, true)) {
            return;
        }
        $this->policy->enrolmentPending($user) && throw new ProblemException(403, 'auth.passkey_enrolment_required');
    }
}
