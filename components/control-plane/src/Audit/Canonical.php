<?php

declare(strict_types=1);

namespace App\Audit;

/** Canonical JSON of the audit chain: object keys sorted (bytewise), UTF-8, no insignificant whitespace; lists keep their order. Byte-identical at every site that hashes events. */
final class Canonical
{
    public static function json(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function hash(string $prevHash, string $canonicalWithoutHash): string
    {
        return 'sha256:'.hash('sha256', $prevHash."\n".$canonicalWithoutHash);
    }

    public static function genesis(): string
    {
        return 'sha256:'.str_repeat('0', 64);
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
            $value === [] && $value = null;
            if ($value === null) {
                return new \stdClass();
            }
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }
        ksort($value, SORT_STRING);

        return array_map(self::normalize(...), $value);
    }
}
