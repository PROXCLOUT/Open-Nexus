<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ProblemException;

/**
 * The address of a worker (ADR-0029, "Adressplan"): `<IP>:7701`, an IP literal (a name is never resolved, DNS is no trust anchor), never loopback,
 * unspecified, multicast, link-local or the cell bridge `10.77.0.0/24` of the main server. The same rules apply in `nexusd join` on the worker.
 */
final class WorkerAddress
{
    public const PORT = 7701;

    /** @return array{ip: string, address: string} normalised `<ip>:7701` (IPv6 in brackets) @throws ProblemException 422 node.address_invalid */
    public static function parse(string $input): array
    {
        $invalid = static fn (): ProblemException => new ProblemException(422, 'node.address_invalid');
        if (!preg_match('/^(?:\[(?<v6>[0-9a-fA-F:.]+)\]|(?<v4>[0-9.]+)):(?<port>\d{1,5})$/', trim($input), $m) || (int) $m['port'] !== self::PORT) {
            throw $invalid();
        }
        $ip = ($m['v6'] ?? '') !== '' ? $m['v6'] : $m['v4'];
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($packed === false || self::blocked($packed)) {
            throw $invalid();
        }
        $canonical = inet_ntop($packed);

        return ['ip' => $canonical, 'address' => (strlen($packed) === 16 ? '['.$canonical.']' : $canonical).':'.self::PORT];
    }

    private static function blocked(string $packed): bool
    {
        if (strlen($packed) === 4) {
            [$a, $b] = [ord($packed[0]), ord($packed[1])];

            return $a === 127 || $a === 0 || $a >= 224 || ($a === 169 && $b === 254) || ($a === 10 && $b === 77 && ord($packed[2]) === 0);
        }
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return true; // IPv4-mapped: no
        }
        $first = ord($packed[0]);

        return $packed === str_repeat("\0", 16) || $packed === str_repeat("\0", 15)."\x01" || $first === 0xff || ($first === 0xfe && (ord($packed[1]) & 0xc0) === 0x80);
    }
}
