<?php

declare(strict_types=1);

namespace App\Nexusd;

use App\Entity\SupportAccess;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Who acts towards nexusd (`X-Nexus-Actor`, part of the signature, contracts/nexusd-ops.md): `<type>:<id>`.
 * A running job sets it (`as()`), a request falls back to the signed-in user, everything else is `system:control-plane`.
 * An acting support session ("view as customer", mode `act`) is `support:<operator>;obo=<customer user>`, never the customer (B-11): the chain of
 * the node must say who really did it.
 */
final class Actor
{
    public const SYSTEM = 'system:control-plane';

    private ?string $current = null;

    public function __construct(private readonly Security $security, private readonly RequestStack $requests)
    {
    }

    public function current(): string
    {
        if ($this->current !== null) {
            return $this->current;
        }
        if (($support = $this->impersonation()) !== null) {
            return $support;
        }
        $user = $this->security->getUser();

        return $user instanceof User ? 'user:'.$user->getId() : self::SYSTEM;
    }

    /** The nexusd actor of the acting support session of the current request, `support:<operator>;obo=<target>`; null without one (view mode only reads, and is no actor of changes) */
    public function impersonation(): ?string
    {
        $access = $this->requests->getCurrentRequest()?->attributes->get('_impersonation');
        if (!$access instanceof SupportAccess || !$access->isActing()) {
            return null;
        }
        $operator = $access->getOperator()?->getId();
        $target = $access->getTargetUser()?->getId();

        return $operator !== null && $target !== null ? 'support:'.$operator.';obo='.$target : null;
    }

    /**
     * Runs the closure with the given actor (job handler); `$userId` null = a system or automation actor given by `$fallback`.
     * `$exact` (a stored `support:…;obo=…`) wins over both.
     */
    public function as(?string $userId, string $fallback, \Closure $run, ?string $exact = null): mixed
    {
        $previous = $this->current;
        $this->current = $exact !== null && preg_match('/^support:[A-Za-z0-9._-]{1,64};obo=[A-Za-z0-9._-]{1,64}$/', $exact) === 1
            ? $exact
            : ($userId === null ? self::asNexusdActor($fallback) : 'user:'.$userId);
        try {
            return $run();
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * Runs the closure as `system:control-plane`. Image services are fail-closed in nexusd (ADR-0028): `image.resolve` and `workload.deploy` with
     * `runtime: image` are only accepted from a `system` or `automation` actor (a curated template install, never a typed request). The human who
     * asked stays in the audit of the control plane (`image.resolved`, the job); only the signed nexusd actor changes.
     */
    public function asSystem(\Closure $run): mixed
    {
        $previous = $this->current;
        $this->current = self::SYSTEM;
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
