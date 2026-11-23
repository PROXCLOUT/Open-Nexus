<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemException;
use App\Entity\SupportAccess;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * First check of an impersonated session, before the capability listener: the fixed deny-list answers `impersonation.forbidden_action` (also for what the target
 * could not do anyway), a read-only session answers every non-GET with `impersonation.read_only`.
 */
#[AsEventListener(priority: 10)]
final readonly class ImpersonationGate
{
    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $access = $request->attributes->get('_impersonation');
        $operation = $request->attributes->get('_route');
        if (!$access instanceof SupportAccess || !is_string($operation)) {
            return;
        }
        if (in_array($operation, ImpersonationPolicy::FORBIDDEN, true)) {
            throw new ProblemException(403, 'impersonation.forbidden_action', ['operationId' => $operation]);
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) && $access->getMode() !== 'act' && $operation !== 'endImpersonation') { // the banner ends its own session
            throw new ProblemException(403, 'impersonation.read_only');
        }
    }
}
