<?php

declare(strict_types=1);

namespace App\Auth;

/** The small subset of CBOR (RFC 8949) WebAuthn needs: integers, byte and text strings, arrays, maps, booleans, null. */
final class Cbor
{
    /** @return array{mixed, int} the first item and the offset after it */
    public static function decode(string $data, int $offset = 0, int $depth = 0): array
    {
        $depth > 16 && throw new \InvalidArgumentException('cbor: too deep');
        $offset < strlen($data) || throw new \InvalidArgumentException('cbor: truncated');
        $initial = ord($data[$offset++]);
        $major = $initial >> 5;
        $info = $initial & 0x1F;
        if ($major === 7) {
            return match ($info) {
                20 => [false, $offset],
                21 => [true, $offset],
                22, 23 => [null, $offset],
                default => throw new \InvalidArgumentException('cbor: unsupported simple value'),
            };
        }
        $length = match (true) {
            $info < 24 => $info,
            $info === 24 => self::uint($data, $offset, 1),
            $info === 25 => self::uint($data, $offset, 2),
            $info === 26 => self::uint($data, $offset, 4),
            $info === 27 => self::uint($data, $offset, 8),
            default => throw new \InvalidArgumentException('cbor: indefinite lengths are not supported'),
        };
        $offset += $info >= 24 ? 1 << ($info - 24) : 0;

        switch ($major) {
            case 0:
                return [$length, $offset];
            case 1:
                return [-1 - $length, $offset];
            case 2:
            case 3:
                $length >= 0 && $offset + $length <= strlen($data) || throw new \InvalidArgumentException('cbor: truncated');

                return [substr($data, $offset, $length), $offset + $length];
            case 4:
                $list = [];
                for ($i = 0; $i < $length; ++$i) {
                    [$list[], $offset] = self::decode($data, $offset, $depth + 1);
                }

                return [$list, $offset];
            case 5:
                $map = [];
                for ($i = 0; $i < $length; ++$i) {
                    [$key, $offset] = self::decode($data, $offset, $depth + 1);
                    [$map[$key], $offset] = self::decode($data, $offset, $depth + 1);
                }

                return [$map, $offset];
            default:
                throw new \InvalidArgumentException('cbor: unsupported type');
        }
    }

    private static function uint(string $data, int $offset, int $bytes): int
    {
        $offset + $bytes <= strlen($data) || throw new \InvalidArgumentException('cbor: truncated');
        $value = 0;
        for ($i = 0; $i < $bytes; ++$i) {
            $value = ($value << 8) | ord($data[$offset + $i]);
        }

        return $value;
    }

    /** Encoder for the tests' software authenticator (and nothing else): ints, strings (byte strings via {@see bytes()}), lists, maps */
    public static function encode(mixed $value): string
    {
        return match (true) {
            is_int($value) && $value >= 0 => self::head(0, $value),
            is_int($value) => self::head(1, -1 - $value),
            $value instanceof CborBytes => self::head(2, strlen($value->bytes)).$value->bytes,
            is_string($value) => self::head(3, strlen($value)).$value,
            is_array($value) && array_is_list($value) => self::head(4, count($value)).implode('', array_map(self::encode(...), $value)),
            is_array($value) => self::head(5, count($value)).implode('', array_map(static fn ($k, $v) => self::encode($k).self::encode($v), array_keys($value), $value)),
            default => throw new \InvalidArgumentException('cbor: cannot encode'),
        };
    }

    public static function bytes(string $raw): CborBytes
    {
        return new CborBytes($raw);
    }

    private static function head(int $major, int $n): string
    {
        return match (true) {
            $n < 24 => chr(($major << 5) | $n),
            $n < 256 => chr(($major << 5) | 24).chr($n),
            $n < 65536 => chr(($major << 5) | 25).pack('n', $n),
            default => chr(($major << 5) | 26).pack('N', $n),
        };
    }
}
