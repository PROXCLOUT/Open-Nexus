<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\ApprovalReauth;
use App\Auth\Authentication;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Support\ContentAccess;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The second line of defence, after the capability listener and before the controller: what an operation demands beyond the capability.
 *  1. (before the capability listener, see ImpersonationGate: read-only and deny-list of impersonated sessions)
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
        private ApprovalReauth $approvalReauth,
        private DeletionPolicy $deletion,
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

        $proof = null;
        if ($this->flags->reauth($operation)) {
            $session = $this->auth->currentSession();
            $token = (string) $request->headers->get('X-Nexus-Reauth');
            $valid = $session !== null && $token !== '' && $this->reauth->valid($token, $user->getId(), $session->getId());
            if (!$valid && !$impersonation instanceof SupportAccess && $session !== null && $this->flags->approval($operation) && ($proof = $this->approvalStandsIn($request, $user, $session->getId())) !== null) {
                $valid = true; // the signature of the second-signature step is the fresh proof ("one prompt"); `$proof` is the method the control plane verified itself
            }
            if ($impersonation instanceof SupportAccess || !$valid) {
                $this->audit->log('reauth.required', ['result' => 'denied', 'metadata' => ['operation' => $operation], 'actor' => ['type' => 'user', 'id' => $user->getId()]]);
                throw new ProblemException(403, 'auth.reauth_required');
            }
            $this->deletionPolicy($request, $operation, $user, $token, $proof);
        }

        if ($this->flags->content($operation)) {
            $this->content->authorize($request, $user, $operation, $impersonation instanceof SupportAccess ? $impersonation : null);
        }
    }

    /**
     * The deletion policy of the operator (`settings.deletion`) for destructive actions: a passkey as the re-authentication when the policy says so,
     * and a reason when the action is confirmed. Customers are not affected. The reason is recorded (`operator.destructive.requested`) before the
     * controller runs, so that it stands in the audit trail whatever the action does afterwards.
     */
    private function deletionPolicy(Request $request, string $operation, User $user, string $token, ?string $proof): void
    {
        if (!$this->deletion->applies($operation, $user)) {
            return;
        }
        $method = $proof ?? ($this->reauth->method($token) ?? 'password');
        if ($this->deletion->confirmMethod() === 'passkey' && $method !== 'passkey') {
            $this->audit->log('reauth.required', ['result' => 'denied', 'metadata' => ['operation' => $operation, 'required_method' => 'passkey', 'method' => $method], 'actor' => ['type' => 'user', 'id' => $user->getId()]]);
            throw new ProblemException(403, 'auth.passkey_required');
        }
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) && !array_is_list($body) ? $body : [];
        // the plan of "Jetzt endgültig löschen" already shows the reason (it always asked for it); every other plan needs none
        if (($body['confirm'] ?? false) === true || str_ends_with($operation, 'Now')) {
            $reason = $this->deletion->reason(Body::of($body), $user);
            ($body['confirm'] ?? false) === true && $this->audit->log('operator.destructive.requested', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['operation' => $operation, 'method' => $method] + ($reason === null ? [] : ['reason' => $reason])]);
        }
    }

    /**
     * Operations with a second signature (`x-approval`): the plan (`confirm` is not true, changes nothing) needs no separate re-authentication for a person
     * who can sign with a passkey, and the executing request is covered by that signature. Everybody else keeps `X-Nexus-Reauth` (ADR-0017 addendum).
     */
    private function approvalStandsIn(Request $request, User $user, string $sessionId): ?string
    {
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        if (($body['confirm'] ?? false) !== true) {
            return $this->approvalReauth->available($user) ? 'passkey' : null;
        }

        return $this->approvalReauth->proves($body, $user, $sessionId);
    }
}
