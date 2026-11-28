<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Challenge;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\ReauthTokens;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Fresh proof of the person (`X-Nexus-Reauth`) and the challenge of the second signature. */
final class ReauthController
{
    public function __construct(
        private readonly Authentication $auth,
        private readonly ReauthTokens $tokens,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly Approvals $approvals,
        private readonly Audit $audit,
    ) {
    }

    #[Op('POST', '/auth/reauth', 'reauth', 'authenticated')]
    public function reauth(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $session = $this->auth->currentSession() ?? throw new ProblemException(403, 'auth.reauth_required');
        $body = Body::from($request);
        $method = $body->string('method');
        in_array($method, ['password', 'totp', 'passkey'], true) || throw ProblemException::invalid('method', 'password, totp or passkey');
        $limiter = $this->auth->limit('reauth|'.$user->getId());

        $ok = match ($method) {
            'password' => $this->hasher->isPasswordValid($user, $body->string('password', 1, 1000)),
            'totp' => $this->auth->verifyTotp($user, $body->string('code', 6, 6)),
            'passkey' => $this->passkey($body, $user, $session->getId()),
        };
        if (!$ok) {
            $this->audit->log('reauth.failed', ['result' => 'failure', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['method' => $method]]);
            throw new ProblemException(401, 'auth.invalid_credentials');
        }
        $limiter->reset();
        $issued = $this->tokens->issue($user->getId(), $session->getId(), $method);
        $this->audit->log('reauth.success', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['method' => $method]]);

        return new JsonResponse(['reauthToken' => $issued['token'], 'expiresAt' => Wire::iso($issued['expiresAt']), 'method' => $method]);
    }

    #[Op('POST', '/auth/reauth/passkey-options', 'getReauthPasskeyOptions', 'authenticated')]
    public function passkeyOptions(#[CurrentUser] User $user): JsonResponse
    {
        $session = $this->auth->currentSession() ?? throw new ProblemException(403, 'auth.reauth_required');
        $this->auth->passkeys($user) === [] && throw new ProblemException(409, 'passkey.none_registered');

        return new JsonResponse($this->auth->passkeyRequestOptions(Challenge::REAUTH, $user, $session->getId()));
    }

    #[Op('POST', '/auth/approval-challenge', 'createApprovalChallenge', 'authenticated')]
    public function approvalChallenge(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        // asked with a valid `X-Nexus-Reauth` of this person and session (the panel sends a token it still holds along with every call): remembered at the challenge
        $session = $this->auth->currentSession();
        $reauth = (string) $request->headers->get('X-Nexus-Reauth');
        $fresh = $session !== null && $reauth !== '' && !$request->attributes->has('_impersonation') && $this->tokens->valid($reauth, $user->getId(), $session->getId()) ? ($this->tokens->method($reauth) ?? 'password') : null;
        $many = $body->all()['targets'] ?? null;
        if (is_array($many) && array_is_list($many) && count($many) > 1) {
            $list = [];
            foreach ($many as $t) {
                is_array($t) && is_string($t['type'] ?? null) && is_string($t['id'] ?? null) || throw ProblemException::invalid('targets', 'list of type and id');
                $list[] = ['type' => $t['type'], 'id' => $t['id']];
            }

            return new JsonResponse($this->approvals->challengeBatch($user, $body->string('op', 1, 60), $list, $fresh));
        }
        $target = $body->object('target');
        is_string($target['type'] ?? null) && is_string($target['id'] ?? null) || throw ProblemException::invalid('target', 'type and id');

        return new JsonResponse($this->approvals->challenge($user, $body->string('op', 1, 60), ['type' => $target['type'], 'id' => $target['id']], $fresh));
    }

    /** "Freigabe-Passkey einrichten" (Administrator, `system.purge`, fresh re-authentication): the link to the registration mode of the approval page. */
    #[Op('POST', '/auth/approver-registration', 'createApproverRegistration', 'system.purge')]
    public function approverRegistration(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->approvals->registrationLink($user));
    }

    private function passkey(Body $body, User $user, string $sessionId): bool
    {
        try {
            $this->auth->verifyPasskey($body->object('credential'), $body->string('optionsId', 1, 26), Challenge::REAUTH, $user, $sessionId);
        } catch (ProblemException) {
            return false;
        }

        return true;
    }
}
