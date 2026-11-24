<?php

declare(strict_types=1);

namespace App\Automation;

/**
 * What a run record may show: keys that name a secret and values that look like one become `***`, long texts are cut,
 * the whole record is bounded. Applied to every step input and output before it is stored.
 */
final class Redact
{
    public const MASK = '***';
    private const KEYS = ['password', 'passwd', 'secret', 'token', 'authorization', 'cookie', 'signature', 'apikey', 'api_key', 'api-key', 'credential', 'privatekey', 'private_key', 'bearer', 'whsec'];
    private const PATTERNS = [
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i',
        '/\bBasic\s+[A-Za-z0-9+\/=]{8,}/',
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/',
        '/\b(?:nxp|nxi|nxsa|nxai|whsec|sk|rk|pk)_[A-Za-z0-9_-]{8,}/',
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s',
        '/(?<=:\/\/)[^\/\s:@]+:[^\/\s@]+(?=@)/',
    ];
    private const QUERY_SECRET = '/([?&](?:token|key|secret|password|signature|sig|apikey|api_key|access_token)=)[^&\s]+/i';
    private const MAX_STRING = 4000;
    private const MAX_ITEMS = 100;
    private const MAX_DEPTH = 6;
    private const MAX_BYTES = 32768;

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function data(array $data): array
    {
        $out = self::walk($data, 0);
        if (strlen((string) json_encode($out)) > self::MAX_BYTES) {
            return ['truncated' => true, 'preview' => mb_substr((string) json_encode($out, JSON_UNESCAPED_UNICODE), 0, 2000)];
        }

        return $out;
    }

    public static function text(string $text): string
    {
        foreach (self::PATTERNS as $pattern) {
            $text = (string) preg_replace($pattern, self::MASK, $text);
        }
        $text = (string) preg_replace(self::QUERY_SECRET, '$1'.self::MASK, $text);

        return mb_strlen($text) > self::MAX_STRING ? mb_substr($text, 0, self::MAX_STRING).'…' : $text;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function walk(array $data, int $depth): array
    {
        $out = [];
        $n = 0;
        foreach ($data as $key => $value) {
            if (++$n > self::MAX_ITEMS) {
                $out['…'] = count($data) - self::MAX_ITEMS;
                break;
            }
            if (is_string($key) && self::secretKey($key)) {
                $out[$key] = self::MASK;
            } elseif (is_array($value)) {
                $out[$key] = $depth >= self::MAX_DEPTH ? '…' : self::walk($value, $depth + 1);
            } else {
                $out[$key] = is_string($value) ? self::text($value) : (is_scalar($value) || $value === null ? $value : '…');
            }
        }

        return $out;
    }

    private static function secretKey(string $key): bool
    {
        $k = strtolower($key);
        foreach (self::KEYS as $needle) {
            if (str_contains($k, $needle)) {
                return true;
            }
        }

        return false;
    }
}
