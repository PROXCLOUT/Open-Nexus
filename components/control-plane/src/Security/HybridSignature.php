<?php

declare(strict_types=1);

namespace App\Security;

/**
 * The hybrid rule of HP-08 for vendor trust anchors (update feed, vulnerability feed): a key file holds exactly one Ed25519 key and at
 * most one ML-DSA-65 key (SPKI PEM blocks, nothing else). The Ed25519 signature must always hold; once the file names an ML-DSA-65
 * key, the ML-DSA-65 signature over the same bytes must hold too, with no fallback. Same rule as nexusd's internal/pqsig.
 */
final class HybridSignature
{
    private const MLDSA65_SPKI_PREFIX = "\x30\x82\x07\xb2\x30\x0b\x06\x09\x60\x86\x48\x01\x65\x03\x04\x03\x12\x03\x82\x07\xa1\x00";
    private const ED25519_SPKI_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    /**
     * @return array{ed: string, pq: ?string}|null the two keys as PEM, null if the file is not exactly that
     */
    public static function parseKeySet(string $pem): ?array
    {
        if (strlen($pem) > 65_536 || preg_match_all('/-----BEGIN PUBLIC KEY-----\r?\n([A-Za-z0-9+\/=\r\n]+?)-----END PUBLIC KEY-----/', $pem, $m) < 1) {
            return null;
        }
        $rest = trim((string) preg_replace('/-----BEGIN PUBLIC KEY-----\r?\n[A-Za-z0-9+\/=\r\n]+?-----END PUBLIC KEY-----/', '', $pem));
        if ($rest !== '') {
            return null; // text outside of the blocks: a damaged or tampered file, never "the first key wins"
        }
        $ed = null;
        $pq = null;
        foreach ($m[1] as $body) {
            $der = base64_decode((string) preg_replace('/\s+/', '', $body), true);
            if (!is_string($der)) {
                return null;
            }
            $block = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
            if (strlen($der) === 44 && str_starts_with($der, self::ED25519_SPKI_PREFIX) && $ed === null) {
                $ed = $block;
            } elseif (strlen($der) === 1974 && str_starts_with($der, self::MLDSA65_SPKI_PREFIX) && $pq === null) {
                $pq = $block;
            } else {
                return null; // another algorithm, or a second key of one kind
            }
        }

        return $ed === null ? null : ['ed' => $ed, 'pq' => $pq];
    }

    public static function requiresPq(string $keySetPem): bool
    {
        return (self::parseKeySet($keySetPem)['pq'] ?? null) !== null;
    }

    /** @param string|null $pqSignatureB64 null = not delivered */
    public static function verify(string $keySetPem, string $message, string $edSignatureB64, ?string $pqSignatureB64): bool
    {
        $set = self::parseKeySet($keySetPem);
        $ed = base64_decode(trim($edSignatureB64), true);
        if ($set === null || $ed === false || strlen($ed) !== 64 || openssl_verify($message, $ed, $set['ed'], 0) !== 1) {
            return false;
        }
        if ($set['pq'] === null) {
            return true;
        }
        $pq = $pqSignatureB64 === null ? false : base64_decode(trim($pqSignatureB64), true);

        return $pq !== false && strlen($pq) === 3309 && @openssl_verify($message, $pq, $set['pq'], 0) === 1;
    }
}
