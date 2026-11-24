<?php

declare(strict_types=1);

namespace App\Automation;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** Runs a piece of work as the owner of an automation: every access check of the API and the services sees the owner, nobody else. */
final readonly class OwnerSession
{
    public function __construct(private TokenStorageInterface $tokens)
    {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function as(User $owner, \Closure $work): mixed
    {
        $owner->overrideGrants(null); // the memberships of now, not of when the user was loaded
        $previous = $this->tokens->getToken();
        $this->tokens->setToken(new UsernamePasswordToken($owner, 'api', $owner->getRoles()));
        try {
            return $work();
        } finally {
            $this->tokens->setToken($previous);
        }
    }
}
