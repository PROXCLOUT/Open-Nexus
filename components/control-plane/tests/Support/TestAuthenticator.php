<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Auth\Cbor;
use App\Auth\WebAuthn;
use App\Entity\User;
use App\Tests\ApiTestCase;

/**
 * A software WebAuthn authenticator for tests: makes a credential (ES256 or EdDSA), answers registration and authentication the way a browser
 * would (clientDataJSON, authenticatorData, signature), with a rising signature counter. Registers itself through the real API.
 */
final class TestAuthenticator
{
    private int $counter = 0;

    private function __construct(
        public readonly string $credentialId,
        public readonly int $alg,
        private readonly string $publicKeyPem,
        private readonly \OpenSSLAsymmetricKey|string $private,
        public readonly string $rpId,
        public readonly string $origin,
    ) {
    }

    /** A new credential that is not registered anywhere yet */
    public static function make(WebAuthn $webauthn, int $alg = WebAuthn::ES256): self
    {
        if ($alg === WebAuthn::ES256) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $pem = openssl_pkey_get_details($key)['key'];
            $private = $key;
        } else {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
            $pem = openssl_pkey_get_details($private)['key'];
        }

        return new self(WebAuthn::b64(random_bytes(24)), $alg, $pem, $private, $webauthn->rpId(), $webauthn->origin());
    }

    /** Registers a credential for the user through the API (`/me/passkeys/options` and `/me/passkeys`) */
    public static function register(ApiTestCase $test, User $user, int $alg = WebAuthn::ES256, string $name = 'Test passkey'): self
    {
        $self = self::make($test->webauthn(), $alg);
        $options = $test->api('POST', '/me/passkeys/options', $user);
        $test->api('POST', '/me/passkeys', $user, ['optionsId' => $options['optionsId'], 'name' => $name, 'credential' => $self->registrationResponse($options['publicKey']['challenge'])]);

        return $self;
    }

    /** `RegistrationResponseJSON` for a challenge (attestation `none`) */
    public function registrationResponse(string $challenge, ?string $origin = null, ?string $rpId = null): array
    {
        $cose = $this->alg === WebAuthn::ES256
            ? [1 => 2, 3 => -7, -1 => 1, -2 => Cbor::bytes($this->ecCoordinate(-2)), -3 => Cbor::bytes($this->ecCoordinate(-3))]
            : [1 => 1, 3 => -8, -1 => 6, -2 => Cbor::bytes(substr((string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $this->publicKeyPem)), -32))];
        $credentialId = WebAuthn::unb64($this->credentialId);
        $authData = hash('sha256', $rpId ?? $this->rpId, true).chr(0x45).pack('N', $this->counter).str_repeat("\0", 16).pack('n', strlen($credentialId)).$credentialId.Cbor::encode($cose);
        $attestation = chr(0xA3).Cbor::encode('fmt').Cbor::encode('none').Cbor::encode('attStmt').chr(0xA0).Cbor::encode('authData').Cbor::encode(Cbor::bytes($authData));

        return [
            'id' => $this->credentialId, 'rawId' => $this->credentialId, 'type' => 'public-key',
            'response' => [
                'clientDataJSON' => WebAuthn::b64(json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin ?? $this->origin, 'crossOrigin' => false])),
                'attestationObject' => WebAuthn::b64($attestation),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * `AuthenticationResponseJSON` for a challenge.
     *
     * @param array{origin?: string, rpId?: string, flags?: int, counter?: int|null, type?: string} $override what a wrong or hostile client would do differently
     */
    public function assertion(string $challenge, array $override = []): array
    {
        $this->counter = ($override['counter'] ?? null) ?? $this->counter + 1;
        $authData = hash('sha256', $override['rpId'] ?? $this->rpId, true).chr($override['flags'] ?? 0x05).pack('N', $this->counter);
        $clientData = json_encode(['type' => $override['type'] ?? 'webauthn.get', 'challenge' => $challenge, 'origin' => $override['origin'] ?? $this->origin, 'crossOrigin' => false]);
        $signed = $authData.hash('sha256', $clientData, true);
        if ($this->alg === WebAuthn::ES256) {
            openssl_sign($signed, $signature, $this->private, OPENSSL_ALGO_SHA256);
        } else {
            openssl_sign($signed, $signature, $this->private, 0);
        }

        return [
            'id' => $this->credentialId, 'rawId' => $this->credentialId, 'type' => 'public-key',
            'response' => ['clientDataJSON' => WebAuthn::b64($clientData), 'authenticatorData' => WebAuthn::b64($authData), 'signature' => WebAuthn::b64($signature), 'userHandle' => null],
        ];
    }

    /** Asks the API for the challenge of a second signature and signs it: the `approval` of a confirmed `x-approval` operation */
    public function approve(ApiTestCase $test, User $as, string $op, array $target, array $override = []): array
    {
        $challenge = $test->api('POST', '/auth/approval-challenge', $as, ['op' => $op, 'target' => $target]);
        $stored = $challenge['publicKey']['challenge'] ?? throw new \LogicException('no challenge: '.json_encode($challenge));

        return ['optionsId' => $challenge['optionsId'], 'credential' => $this->assertion($stored, $override)];
    }

    public function publicKeyPem(): string
    {
        return $this->publicKeyPem;
    }

    private function ecCoordinate(int $which): string
    {
        $details = openssl_pkey_get_details($this->private);

        return str_pad($which === -2 ? $details['ec']['x'] : $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }
}
