<?php

declare(strict_types=1);

namespace App\Auth;

use App\Entity\Passkey;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * WebAuthn (W3C Level 3) for passkeys: registration (attestation `none`) and assertion verification with ES256 (-7) and EdDSA (-8).
 * Checks type, challenge, origin, rpIdHash, user presence (and verification), the signature and the signature counter.
 * The relying party is this panel: `NEXUS_RP_ID` and `NEXUS_ORIGIN` (default: derived from `DEFAULT_URI`).
 */
final class WebAuthn
{
    public const ES256 = -7;
    public const EDDSA = -8;
    private const UP = 0x01;
    private const UV = 0x04;
    private const BE = 0x08;
    private const AT = 0x40;

    private readonly string $rpId;
    private readonly string $origin;

    public function __construct(
        #[Autowire('%env(NEXUS_RP_ID)%')] string $rpId,
        #[Autowire('%env(NEXUS_ORIGIN)%')] string $origin,
        #[Autowire('%env(DEFAULT_URI)%')] string $panelUri,
    ) {
        $parts = parse_url($panelUri) ?: [];
        $this->origin = $origin !== '' ? $origin : ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? 'localhost').(isset($parts['port']) ? ':'.$parts['port'] : '');
        $this->rpId = $rpId !== '' ? $rpId : ($parts['host'] ?? 'localhost');
    }

    public function rpId(): string
    {
        return $this->rpId;
    }

    public function origin(): string
    {
        return $this->origin;
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return $raw === false ? throw new WebAuthnException('not base64url') : $raw;
    }

    public static function challenge(): string
    {
        return self::b64(random_bytes(32));
    }

    /** `PublicKeyCredentialRequestOptionsJSON` */
    public function requestOptions(string $challenge, array $credentialIds = []): array
    {
        $options = ['challenge' => $challenge, 'timeout' => 300000, 'rpId' => $this->rpId, 'userVerification' => 'required'];
        $credentialIds === [] || $options['allowCredentials'] = array_map(static fn (string $id) => ['type' => 'public-key', 'id' => $id], $credentialIds);

        return $options;
    }

    /** `PublicKeyCredentialCreationOptionsJSON` @param list<Passkey> $existing */
    public function creationOptions(User $user, string $challenge, array $existing): array
    {
        return [
            'challenge' => $challenge,
            'rp' => ['id' => $this->rpId, 'name' => 'OpenNexus'],
            'user' => ['id' => self::b64($user->getId()), 'name' => $user->getEmail(), 'displayName' => $user->getName()],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => self::ES256], ['type' => 'public-key', 'alg' => self::EDDSA]],
            'timeout' => 300000,
            'excludeCredentials' => array_map(static fn (Passkey $p) => ['type' => 'public-key', 'id' => $p->getCredentialId()], $existing),
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'required'],
            'attestation' => 'none',
        ];
    }

    /**
     * @param array<string, mixed> $credential `RegistrationResponseJSON`
     *
     * @return array{credentialId: string, publicKeyPem: string, alg: int, signCount: int, backedUp: bool, transports: list<string>}
     *
     * @throws WebAuthnException
     */
    public function verifyRegistration(array $credential, string $challenge): array
    {
        $response = $credential['response'] ?? null;
        is_array($response) && is_string($response['clientDataJSON'] ?? null) && is_string($response['attestationObject'] ?? null) || throw new WebAuthnException('malformed');
        $this->checkClientData(self::unb64($response['clientDataJSON']), 'webauthn.create', $challenge);
        try {
            [$attestation] = Cbor::decode(self::unb64($response['attestationObject']));
        } catch (\InvalidArgumentException $e) {
            throw new WebAuthnException('attestation: '.$e->getMessage());
        }
        is_array($attestation) && ($attestation['fmt'] ?? null) === 'none' || throw new WebAuthnException('attestation format must be none');
        $authData = $attestation['authData'] ?? null;
        is_string($authData) && strlen($authData) >= 55 || throw new WebAuthnException('authData malformed');
        $flags = ord($authData[32]);
        hash_equals(hash('sha256', $this->rpId, true), substr($authData, 0, 32)) || throw new WebAuthnException('rpIdHash');
        ($flags & self::UP) !== 0 && ($flags & self::UV) !== 0 && ($flags & self::AT) !== 0 || throw new WebAuthnException('flags');
        $signCount = unpack('N', substr($authData, 33, 4))[1];
        $idLength = unpack('n', substr($authData, 53, 2))[1];
        $credentialId = substr($authData, 55, $idLength);
        strlen($credentialId) === $idLength && $idLength > 0 && $idLength <= 1023 || throw new WebAuthnException('credential id');
        try {
            [$cose] = Cbor::decode($authData, 55 + $idLength);
        } catch (\InvalidArgumentException $e) {
            throw new WebAuthnException('public key: '.$e->getMessage());
        }
        [$pem, $alg] = self::coseToPem(is_array($cose) ? $cose : []);
        isset($credential['id']) && is_string($credential['id']) && hash_equals(self::b64($credentialId), $credential['id']) || throw new WebAuthnException('credential id mismatch');

        return [
            'credentialId' => self::b64($credentialId),
            'publicKeyPem' => $pem,
            'alg' => $alg,
            'signCount' => $signCount,
            'backedUp' => ($flags & self::BE) !== 0,
            'transports' => array_values(array_filter(is_array($response['transports'] ?? null) ? $response['transports'] : [], 'is_string')),
        ];
    }

    /**
     * Verifies an assertion against a registered passkey.
     *
     * @param array<string, mixed> $credential `AuthenticationResponseJSON`
     *
     * @return int the new signature counter
     *
     * @throws WebAuthnException
     */
    public function verifyAssertion(array $credential, string $challenge, Passkey $passkey): int
    {
        $response = $credential['response'] ?? null;
        is_array($response) && is_string($response['clientDataJSON'] ?? null) && is_string($response['authenticatorData'] ?? null) && is_string($response['signature'] ?? null) || throw new WebAuthnException('malformed');
        hash_equals($passkey->getCredentialId(), (string) ($credential['id'] ?? '')) || throw new WebAuthnException('credential id');
        $clientData = self::unb64($response['clientDataJSON']);
        $this->checkClientData($clientData, 'webauthn.get', $challenge);
        $authData = self::unb64($response['authenticatorData']);
        strlen($authData) >= 37 || throw new WebAuthnException('authData malformed');
        hash_equals(hash('sha256', $this->rpId, true), substr($authData, 0, 32)) || throw new WebAuthnException('rpIdHash');
        $flags = ord($authData[32]);
        ($flags & self::UP) !== 0 && ($flags & self::UV) !== 0 || throw new WebAuthnException('user presence and verification are required');
        $count = unpack('N', substr($authData, 33, 4))[1];
        $stored = $passkey->getSignCount();
        // a counter that does not rise hints at a cloned key; authenticators without a counter always send 0
        ($count !== 0 || $stored !== 0) && $count <= $stored && throw new WebAuthnException('signCount did not increase');
        $signed = $authData.hash('sha256', $clientData, true);
        $signature = self::unb64($response['signature']);
        $valid = match ($passkey->getAlg()) {
            self::ES256 => openssl_verify($signed, $signature, $passkey->getPublicKeyPem(), OPENSSL_ALGO_SHA256) === 1,
            self::EDDSA => openssl_verify($signed, $signature, $passkey->getPublicKeyPem(), 0) === 1,
            default => false,
        };
        $valid || throw new WebAuthnException('signature');

        return $count;
    }

    private function checkClientData(string $json, string $type, string $challenge): void
    {
        $data = json_decode($json, true);
        is_array($data) || throw new WebAuthnException('clientDataJSON malformed');
        ($data['type'] ?? null) === $type || throw new WebAuthnException('type');
        is_string($data['challenge'] ?? null) && hash_equals($challenge, rtrim($data['challenge'], '=')) || throw new WebAuthnException('challenge');
        is_string($data['origin'] ?? null) && hash_equals($this->origin, $data['origin']) || throw new WebAuthnException('origin');
        ($data['crossOrigin'] ?? false) === false || throw new WebAuthnException('crossOrigin');
    }

    /**
     * @param array<int, mixed> $cose
     *
     * @return array{string, int} SPKI PEM and COSE algorithm
     */
    private static function coseToPem(array $cose): array
    {
        $alg = $cose[3] ?? null;
        if ($alg === self::ES256 && ($cose[1] ?? null) === 2 && ($cose[-1] ?? null) === 1 && is_string($cose[-2] ?? null) && is_string($cose[-3] ?? null) && strlen($cose[-2]) === 32 && strlen($cose[-3]) === 32) {
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').chr(4).$cose[-2].$cose[-3];
        } elseif ($alg === self::EDDSA && ($cose[1] ?? null) === 1 && ($cose[-1] ?? null) === 6 && is_string($cose[-2] ?? null) && strlen($cose[-2]) === 32) {
            $der = hex2bin('302a300506032b6570032100').$cose[-2];
        } else {
            throw new WebAuthnException('unsupported public key (ES256 and EdDSA only)');
        }

        return ["-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END PUBLIC KEY-----', $alg];
    }
}
