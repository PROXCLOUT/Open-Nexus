<?php

declare(strict_types=1);

namespace App\Nexusd;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * The control plane's identity towards nexusd: Ed25519 and, once configured, ML-DSA-65 (HP-08, contracts/nexusd-ops.md
 * `X-Nexus-Signature-PQ`). Both sign the same bytes. nexusd requires the second signature as soon as its trusted-keys.pem holds the
 * ML-DSA-65 key; so the rollout is: configure NEXUSD_PQ_KEY here first, then add the public key on the node.
 */
final class Signer
{
    private ?\OpenSSLAsymmetricKey $key = null;
    private ?\OpenSSLAsymmetricKey $pqKey = null;

    /**
     * @param string $keyPath   PKCS#8 PEM Ed25519 private key, absolute or relative to the project
     * @param string $pqKeyPath PKCS#8 PEM ML-DSA-65 private key; '' = no second signature (classical key set)
     */
    public function __construct(
        #[Autowire('%env(NEXUSD_KEY)%')]
        private readonly string $keyPath,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%env(NEXUSD_PQ_KEY)%')]
        private readonly string $pqKeyPath = '',
    ) {
    }

    /** @return string Base64 Ed25519 signature */
    public function sign(string $message): string
    {
        openssl_sign($message, $signature, $this->key(), 0) || throw new NexusdException('nexusd.key_missing');

        return base64_encode($signature);
    }

    /** @return string|null Base64 ML-DSA-65 signature of the same message, null without a configured ML-DSA-65 key */
    public function signPq(string $message): ?string
    {
        $key = $this->pqKey();
        if ($key === null) {
            return null;
        }
        openssl_sign($message, $signature, $key, 0) || throw new NexusdException('nexusd.pq_key_unusable');

        return base64_encode($signature);
    }

    /**
     * The signature headers of a request (X-Nexus-Signature and, with an ML-DSA-65 key, X-Nexus-Signature-PQ).
     *
     * @return array<string, string>
     */
    public function headers(string $message): array
    {
        $pq = $this->signPq($message);

        return ['X-Nexus-Signature' => $this->sign($message)] + ($pq === null ? [] : ['X-Nexus-Signature-PQ' => $pq]);
    }

    /** SPKI PEM of the Ed25519 key: handed to workers for their `trusted_keys` */
    public function publicKey(): string
    {
        return openssl_pkey_get_details($this->key())['key'];
    }

    /** SPKI PEM of the ML-DSA-65 key, null without one */
    public function pqPublicKey(): ?string
    {
        $key = $this->pqKey();

        return $key === null ? null : openssl_pkey_get_details($key)['key'];
    }

    private function key(): \OpenSSLAsymmetricKey
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $pem = @file_get_contents(Path::makeAbsolute($this->keyPath, $this->projectDir));
        $key = $pem === false ? false : openssl_pkey_get_private($pem);

        return $this->key = $key ?: throw new NexusdException('nexusd.key_missing');
    }

    /** A configured but unreadable or foreign key is an error, never a silent fallback to Ed25519 only. */
    private function pqKey(): ?\OpenSSLAsymmetricKey
    {
        if ($this->pqKeyPath === '') {
            return null;
        }
        if ($this->pqKey !== null) {
            return $this->pqKey;
        }
        $pem = @file_get_contents(Path::makeAbsolute($this->pqKeyPath, $this->projectDir));
        $key = $pem === false ? false : openssl_pkey_get_private($pem);
        // OpenSSL >= 3.5 reports ML-DSA keys with type -1 (no PHP constant); the SPKI then carries the ML-DSA-65 OID 2.16.840.1.101.3.4.3.18
        $spki = $key === false ? '' : (string) (openssl_pkey_get_details($key)['key'] ?? '');
        if ($key === false || !self::isMlDsa65($spki)) {
            throw new NexusdException('nexusd.pq_key_missing');
        }

        return $this->pqKey = $key;
    }

    private static function isMlDsa65(string $spkiPem): bool
    {
        $der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $spkiPem) ?? '', true);

        // SEQUENCE { SEQUENCE { OID 2.16.840.1.101.3.4.3.18 }, BIT STRING (1952 bytes) }
        return is_string($der) && strlen($der) === 1974 && str_contains(substr($der, 0, 22), "\x06\x09\x60\x86\x48\x01\x65\x03\x04\x03\x12");
    }
}
