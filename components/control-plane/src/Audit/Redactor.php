<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * Redaction at the source (contracts/audit-events.md): runs when an event is created, never when it is shown.
 * Two nets: keys that name a secret (deny-list, matched on the normalized key) and values that look like one (patterns: bearer and API tokens,
 * private keys, JWTs, URLs with credentials, provider keys). Values are also capped, so a payload cannot be smuggled in as "metadata".
 * Reading `[redacted]` in an audit event is the sign that the net worked.
 */
final class Redactor
{
    public const MASK = '[redacted]';
    private const MAX_STRING = 300;
    private const MAX_DEPTH = 4;
    private const MAX_ITEMS = 50;

    /** Substrings of a normalized key (lower case, letters and digits only) that mark a secret or a payload */
    private const DENY_KEYS = [
        'password', 'passwd', 'passphrase', 'secret', 'token', 'authorization', 'cookie', 'signature', 'credential', 'privatekey', 'apikey', 'accesskey',
        'bearer', 'recoverycode', 'recoverycodes', 'totp', 'clientdatajson', 'authenticatordata', 'attestation', 'assertion', 'approval', 'passwordhash',
        'envvalue', 'dotenv', 'tsig', 'dkim', 'smtp', 'x-nexus', 'xnexus', 'session', 'cvv', 'cardnumber', 'pem', 'keypem', 'payload', 'body', 'headers', 'query',
    ];
    /** Keys that are exactly these are values of secrets or environment variables */
    private const DENY_EXACT = ['value', 'values', 'env', 'environment_variables', 'content', 'text', 'line', 'lines', 'output', 'input', 'challenge', 'nonce'];
    /** Exceptions: names that contain a deny substring but are metadata (identifiers, counts, flags) */
    private const ALLOW_KEYS = ['session_id', 'sessionid', 'token_id', 'tokenid', 'token_prefix', 'tokenprefix', 'secret_name', 'secretname', 'secret', 'tokens_revoked', 'tokens_in', 'tokens_out', 'sessions_revoked', 'session_count', 'credential_id', 'credentialid', 'error_code', 'errorcode'];
    private const PATTERNS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s',
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i',
        '/\bBasic\s+[A-Za-z0-9+\/=]{8,}/',
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/',
        '/\b(?:nxp|nxi|nxsa|nxai)_[A-Za-z0-9_-]{8,}/',
        '/\b(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{6,}/',
        '/\bwhsec_[A-Za-z0-9]{6,}/',
        '/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/',
        '/(?<=:\/\/)[^\/\s:@]+:[^\/\s@]+(?=@)/',
        '/([?&](?:token|key|secret|password|signature|sig|apikey|api_key|access_token)=)[^&\s]+/i',
    ];

    /**
     * @param array<mixed> $metadata
     *
     * @return array<mixed>
     */
    public static function redact(array $metadata, int $depth = 0): array
    {
        $out = [];
        $count = 0;
        foreach ($metadata as $key => $value) {
            if (++$count > self::MAX_ITEMS) {
                $out['_truncated'] = true;
                break;
            }
            if (is_string($key) && self::deniedKey($key)) {
                $out[$key] = self::MASK;
                continue;
            }
            $out[$key] = match (true) {
                is_array($value) => $depth >= self::MAX_DEPTH ? self::MASK : self::redact($value, $depth + 1),
                is_string($value) => self::redactString($value),
                is_scalar($value) || $value === null => $value,
                $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
                $value instanceof \BackedEnum => $value->value,
                default => self::MASK,
            };
        }

        return $out;
    }

    /** Masks everything that looks like a secret without shortening the text (log lines that go to a KI model) */
    public static function scrub(string $text): string
    {
        foreach (self::PATTERNS as $pattern) {
            $text = (string) preg_replace_callback($pattern, static fn (array $m) => isset($m[1]) && $m[1] !== '' && str_starts_with($m[0], $m[1]) ? $m[1].self::MASK : self::MASK, $text);
        }

        return $text;
    }

    public static function redactString(string $text): string
    {
        $text = self::scrub($text);

        return mb_strlen($text) > self::MAX_STRING ? mb_substr($text, 0, self::MAX_STRING).'…' : $text;
    }

    private static function deniedKey(string $key): bool
    {
        $lower = strtolower($key);
        if (in_array($lower, self::ALLOW_KEYS, true)) {
            return false;
        }
        if (in_array($lower, self::DENY_EXACT, true)) {
            return true;
        }
        $normalized = preg_replace('/[^a-z0-9-]/', '', $lower) ?? '';
        foreach (self::DENY_KEYS as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }
}
