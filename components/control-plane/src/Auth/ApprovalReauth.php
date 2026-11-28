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
 * The browser ceremony (`credential`, a login passkey the control plane can check itself) is verified here. An envelope from the approval page of nexusd
 * (dedicated approver passkey, so a person without a login passkey can sign too, 2026-11-28) cannot be verified here; it counts when it belongs to this
 * person's and session's own unused challenge (see `envelopeBelongsToSession`). This only stands in for the re-authentication; nexusd verifies the
 * assertion as second signature independently, and `Approvals` binds it to operation and target and consumes the challenge when it relays it.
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
     *
     * @return string|null the method of the proof (`passkey`: a login passkey signed, verified here; otherwise the method of the re-authentication the
     *                     challenge of an approval-page envelope was asked with), null without a proof
     */
    public function proves(array $body, User $user, string $sessionId): ?string
    {
        $assertions = $body['approvals'] ?? (isset($body['approval']) ? [$body['approval']] : []);
        if (!is_array($assertions) || !array_is_list($assertions)) {
            return null;
        }
        foreach ($assertions as $assertion) {
            if (is_array($assertion) && is_array($assertion['envelope'] ?? null) && ($method = $this->envelopeBelongsToSession($assertion, $user, $sessionId)) !== null) {
                return $method;
            }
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

            return 'passkey';
        }

        return null;
    }

    /**
     * An envelope of the approval page of nexusd (dedicated approver passkey, other origin) cannot be checked here: its key is not ours. What is checked
     * is that it was made for a challenge of THIS person and session (unused, long enough valid), that it is complete and names exactly that
     * challenge's nonce and expiry (and, for a batch, its cells). The signature itself is verified by nexusd, and `Approvals::fromAssertion` (which the
     * operation calls next) binds it to the exact operation and target and consumes the challenge: a forged envelope still fails there, so it opens nothing.
     *
     * That binding alone is no proof of the person: whoever holds the session can ask for a challenge and write an envelope around its nonce, and where
     * an operation reaches no cell (external mail server, a subscription without projects, a backup without a snapshot) nothing would ever check the
     * signature; where it does, the cells would be stopped before nexusd refuses (checkpoint 2, ST-02). So the envelope only counts for a challenge that
     * was itself asked with a fresh `X-Nexus-Reauth`: the person proved who they are (password, TOTP or passkey, verified here) when the signing began,
     * and need not do it again when it ends. The returned method is that of this proof, never "passkey" on the word of an unverified envelope.
     *
     * @param array<string, mixed> $assertion
     */
    private function envelopeBelongsToSession(array $assertion, User $user, string $sessionId): ?string
    {
        $envelope = $assertion['envelope'];
        foreach (['credentialId', 'clientDataJSON', 'authenticatorData', 'signature'] as $field) {
            if (!is_string($envelope[$field] ?? null) || $envelope[$field] === '') {
                return null;
            }
        }
        if (($envelope['type'] ?? 'webauthn') !== 'webauthn' || !is_string($assertion['optionsId'] ?? null)) {
            return null;
        }
        $stored = $this->em->find(Challenge::class, $assertion['optionsId']);
        if ($stored === null || $stored->getPurpose() !== Challenge::APPROVAL || !$stored->isUsable() || $stored->getUserId() !== $user->getId() || $stored->getSessionId() !== $sessionId) {
            return null;
        }
        $data = $stored->getData();
        if (($envelope['nonce'] ?? null) !== ($data['nonce'] ?? false) || ($envelope['notAfter'] ?? null) !== ($data['notAfter'] ?? false) || !is_string($data['notAfter']) || strtotime($data['notAfter']) - time() < 30) {
            return null;
        }
        if (isset($data['targets']) && array_values((array) ($envelope['targets'] ?? $data['targets'])) !== array_values($data['targets'])) {
            return null;
        }
        if (!is_string($data['reauth'] ?? null) || $data['reauth'] === '') {
            return null; // the challenge was not asked with a fresh re-authentication: the executing request needs `X-Nexus-Reauth` itself
        }
        $this->audit->log('reauth.success', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'metadata' => ['method' => 'approval_page', 'proof' => $data['reauth']]]);

        return $data['reauth'];
    }
}
