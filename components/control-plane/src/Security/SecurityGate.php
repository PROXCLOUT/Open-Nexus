<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\Authentication;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Support\ContentAccess;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The second line of defence, after the capability listener and before the controller: what an operation demands beyond the capability.
 *  1. impersonation: a read-only session answers every non-GET with `impersonation.read_only`; the fixed deny-list is refused (`impersonation.forbidden_action`)
 *  2. `x-reauth`: a valid `X-Nexus-Reauth` of this person and session, else `auth.reauth_required` (never satisfiable while impersonating)
 *  3. `x-content`: an operator (platform role, no membership there) needs an active support grant; every use is recorded
 * The flags come from `contracts/openapi.yaml` via `OperationFlags`; nothing is listed twice.
 */
#[AsEventListener(priority: -10)]
final readonly class SecurityGate
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private OperationFlags $flags,
        private ReauthTokens $reauth,
        private Authentication $auth,
        private ContentAccess $content,
        private Audit $audit,
    ) {
    }

    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $operation = $request->attributes->get('_route');
        $user = $this->tokens->getToken()?->getUser();
        if (!is_string($operation) || !str_starts_with($request->getPathInfo(), '/api/v1') || !$user instanceof User) {
            return;
        }
        $impersonation = $request->attributes->get('_impersonation');
        if ($impersonation instanceof SupportAccess) {
            if (in_array($operation, ImpersonationPolicy::FORBIDDEN, true)) {
                throw new ProblemException(403, 'impersonation.forbidden_action', ['operationId' => $operation]);
            }
            if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) && $impersonation->getMode() !== 'act' && $operation !== 'endImpersonation') { // the banner ends its own session
                throw new ProblemException(403, 'impersonation.read_only');
            }
        }

        if ($this->flags->reauth($operation)) {
            $session = $this->auth->currentSession();
            $token = (string) $request->headers->get('X-Nexus-Reauth');
            if ($impersonation instanceof SupportAccess || $session === null || $token === '' || !$this->reauth->valid($token, $user->getId(), $session->getId())) {
                $this->audit->log('reauth.required', ['result' => 'denied', 'metadata' => ['operation' => $operation], 'actor' => ['type' => 'user', 'id' => $user->getId()]]);
                throw new ProblemException(403, 'auth.reauth_required');
            }
        }

        if ($this->flags->content($operation)) {
            $this->content->authorize($request, $user, $operation, $impersonation instanceof SupportAccess ? $impersonation : null);
        }
    }
}
