<?php

declare(strict_types=1);

namespace App\Auth;

use App\Audit\Audit;
use App\Entity\Challenge;
use App\Entity\Passkey;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "One prompt instead of two" (ADR-0017 addendum 2026-11-28): a valid second-signature assertion of the signed-in person is also a fresh re-authentication.
 * It proves the same human, just now, with user verification (passkey, UV flag), over a challenge that was made for this session and is still unused.
 * Only the browser ceremony counts (`credential`, a login passkey the control plane can check itself); an envelope from the approval page of nexusd
 * is not checkable here and still needs the normal `X-Nexus-Reauth`. This only stands in for the re-authentication; nexusd verifies the assertion
 * as second signature independently, and `Approvals` consumes the challenge when it relays it.
 */
final readonly class ApprovalReauth
{
    public function __construct(
        private EntityManagerInterface $em,
        private WebAuthn $webauthn,
        private Audit $audit,
    ) {
    }

    /** Whether the person has a passkey that could sign (otherwise the plan still asks for the normal re-authentication). */
    public function available(User $user): bool
    {
        return $this->em->getRepository(Passkey::class)->count(['user' => $user]) > 0;
    }

    /**
     * @param array<string, mixed> $body the decoded request body
     */
    public function proves(array $body, User $user, string $sessionId): bool
    {
        $assertions = $body['approvals'] ?? (isset($body['approval']) ? [$body['approval']] : []);
        if (!is_array($assertions) || !array_is_list($assertions)) {
            return false;
        }
        foreach ($assertions as $assertion) {
            if (!is_array($assertion) || !is_array($assertion['credential'] ?? null) || !is_string($assertion['optionsId'] ?? null) || !is_string($assertion['credential']['id'] ?? null)) {
                continue;
            }
            $stored = $this->em->find(Challenge::class, $assertion['optionsId']);
            if ($stored === null || $stored->getPurpose() !== Challenge::APPROVAL || !$stored->isUsable() || $stored->getUserId() !== $user->getId() || $stored->getSessionId() !== $sessionId) {
                continue;
            }
            $passkey = $this->em->getRepository(Passkey::class)->findOneBy(['credentialId' => $assertion['credential']['id']]);
            if ($passkey === null || $passkey->getUser()->getId() !== $user->getId()) {
                continue;
            }
            try {
                $count = $this->webauthn->verifyAssertion($assertion['credential'], (string) ($stored->getData()['challenge'] ?? ''), $passkey);
            } catch (WebAuthnException) {
                continue;
            }
            $passkey->used($count);
            $this->em->flush();
            $this->audit->log('reauth.success', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['method' => 'approval_passkey']]);

            return true;
        }

        return false;
    }
}
