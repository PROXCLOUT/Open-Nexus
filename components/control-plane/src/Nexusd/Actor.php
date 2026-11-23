<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who acts towards nexusd (`X-Nexus-Actor`, part of the signature, contracts/nexusd-ops.md): `<type>:<id>`.
 * A running job sets it (`run()`), a request falls back to the signed-in user, everything else is `system:control-plane`.
 */
final class Actor
{
    public const SYSTEM = 'system:control-plane';

    private ?string $current = null;

    public function __construct(private readonly Security $security)
    {
    }

    public function current(): string
    {
        if ($this->current !== null) {
            return $this->current;
        }
        $user = $this->security->getUser();

        return $user instanceof User ? 'user:'.$user->getId() : self::SYSTEM;
    }

    /** Runs the closure with the given actor (job handler); `$userId` null = a system or automation actor given by `$fallback`. */
    public function as(?string $userId, string $fallback, \Closure $run): mixed
    {
        $previous = $this->current;
        $this->current = $userId === null ? self::asNexusdActor($fallback) : 'user:'.$userId;
        try {
            return $run();
        } finally {
            $this->current = $previous;
        }
    }

    /** "system", "automation:<id>" or an e-mail address of a deleted user → a valid actor of at most 128 ASCII characters */
    private static function asNexusdActor(string $actor): string
    {
        $actor = preg_replace('/[^A-Za-z0-9:._;=-]/', '', $actor) ?? '';
        if (preg_match('/^(user|automation|agent|extension|support|system):[A-Za-z0-9._-]+/', $actor) !== 1) {
            return self::SYSTEM;
        }

        return substr($actor, 0, 128);
    }
}
