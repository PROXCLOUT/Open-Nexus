<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Api\ProblemException;
use App\Auth\Authentication;
use App\Entity\User;
use App\Security\ReauthTokens;
use Symfony\Component\HttpFoundation\Request;

/** `x-reauth` of operations where only some changes need it ("bedingt"): the same proof as the security gate, asked for by the controller. */
final readonly class ConditionalReauth
{
    public function __construct(private Authentication $auth, private ReauthTokens $reauth)
    {
    }

    /** @throws ProblemException 403 auth.reauth_required */
    public function require(Request $request, User $user): void
    {
        $session = $this->auth->currentSession();
        $token = (string) $request->headers->get('X-Nexus-Reauth');
        if ($request->attributes->get('_impersonation') !== null || $session === null || $token === '' || !$this->reauth->valid($token, $user->getId(), $session->getId())) {
            throw new ProblemException(403, 'auth.reauth_required');
        }
    }
}
