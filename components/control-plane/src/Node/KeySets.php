<?php

declare(strict_types=1);

namespace App\Node;

/** Key sets and their fingerprint exactly as nexusd computes them (internal/pubkey `SetFingerprint`): SHA-256 over the sorted single fingerprints (SHA-256 of the DER). */
final class KeySets
{
    /** @param list<string> $pems SPKI PEMs @return string 64 hex characters, "" if a key does not parse */
    public static function fingerprint(array $pems): string
    {
        $singles = [];
        foreach ($pems as $pem) {
            $der = self::der($pem);
            if ($der === null) {
                return '';
            }
            $singles[] = hash('sha256', $der, true);
        }
        if ($singles === []) {
            return '';
        }
        sort($singles, SORT_STRING);

        return hash('sha256', implode('', $singles));
    }

    /** The strict form nexusd accepts for Ed25519: one `PUBLIC KEY` block, nothing else, a 44 byte SPKI */
    public static function isEd25519Pem(string $pem): bool
    {
        $der = self::der($pem);

        return $der !== null && strlen($der) === 44 && str_starts_with($der, (string) hex2bin('302a300506032b6570032100'));
    }

    /** The strict form nexusd accepts for ML-DSA-65 (ADR-0029 MN-40): one `PUBLIC KEY` block, a 1974 byte SPKI with the id-ml-dsa-65 OID */
    public static function isMlDsa65Pem(string $pem): bool
    {
        $der = self::der($pem);

        return $der !== null && strlen($der) === 1974 && str_starts_with($der, (string) hex2bin('308207b2300b0609608648016503040312038207a100'));
    }

    /**
     * A key set as nexusd accepts it for a node or relay identity: 1 to 8 keys, each Ed25519 or ML-DSA-65, no key twice, at least one Ed25519 key
     * (the TLS key; the ML-DSA-65 key proves on the channel).
     *
     * @param list<mixed> $keys
     */
    public static function validSet(array $keys): bool
    {
        if ($keys === [] || count($keys) > 8 || !array_is_list($keys)) {
            return false;
        }
        $ed = false;
        foreach ($keys as $key) {
            if (!is_string($key) || !(self::isEd25519Pem($key) || self::isMlDsa65Pem($key))) {
                return false;
            }
            $ed = $ed || self::isEd25519Pem($key);
        }

        return $ed && count(array_unique(array_map(static fn (string $k) => self::der($k), $keys))) === count($keys);
    }

    /** 32 hex characters in blocks of four, what a human compares */
    public static function display(string $fingerprint): string
    {
        return implode(' ', str_split(substr($fingerprint, 0, 32), 4));
    }

    private static function der(string $pem): ?string
    {
        if (strlen($pem) > 4096 || !preg_match('/\A-----BEGIN PUBLIC KEY-----\r?\n([A-Za-z0-9+\/=\r\n]+)-----END PUBLIC KEY-----\r?\n?\z/', $pem, $m)) {
            return null;
        }
        $der = base64_decode(str_replace(["\r", "\n"], '', $m[1]), true);

        return $der === false || $der === '' ? null : $der;
    }
}
