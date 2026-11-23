<?php

declare(strict_types=1);

namespace App\Hosting\Ssh;

use App\Api\ProblemException;

/** Checks OpenSSH public key lines: one line, no options (`command=`, `from=`, …), known types, RSA at least 3072 bit. `422 ssh.key_invalid` with `params.reason`. */
final class SshKeys
{
    public const TYPES = ['ssh-ed25519' => 'ed25519', 'ecdsa-sha2-nistp256' => 'ecdsa', 'ecdsa-sha2-nistp384' => 'ecdsa', 'ecdsa-sha2-nistp521' => 'ecdsa', 'ssh-rsa' => 'rsa'];
    public const RSA_MIN_BITS = 3072;

    /**
     * @param list<string> $allowedTypes `ed25519`, `ecdsa`, `rsa`
     *
     * @return array{publicKey: string, comment: string|null, fingerprint: string, type: string, addedAt: string}
     */
    public static function parse(string $line, array $allowedTypes = ['ed25519', 'ecdsa', 'rsa']): array
    {
        $line = trim($line);
        if ($line === '' || preg_match('/[\r\n\x00]/', $line) === 1 || strlen($line) > 4096) {
            throw self::invalid('format');
        }
        $parts = preg_split('/\s+/', $line, 3) ?: [];
        $type = $parts[0] ?? '';
        if (!isset(self::TYPES[$type])) {
            throw self::invalid(preg_match('/^[a-z-]+=|^no-|^[a-z-]+,/', $type) === 1 || str_contains($type, '=') ? 'options' : 'type');
        }
        $kind = self::TYPES[$type];
        in_array($kind, $allowedTypes, true) || throw self::invalid('type');
        $blob = base64_decode($parts[1] ?? '', true);
        ($blob === false || $blob === '') && throw self::invalid('format');
        $fields = self::fields((string) $blob);
        ($fields !== null && ($fields[0] ?? null) === $type) || throw self::invalid('format');
        if ($kind === 'rsa') {
            $bits = (strlen(ltrim($fields[2] ?? '', "\0"))) * 8;
            $bits >= self::RSA_MIN_BITS || throw self::invalid('length');
        }

        return [
            'publicKey' => $type.' '.$parts[1], 'comment' => isset($parts[2]) ? mb_substr($parts[2], 0, 100) : null,
            'fingerprint' => 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) $blob, true)), '='), 'type' => $kind, 'addedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** @return list<string>|null the length-prefixed strings of a key blob */
    private static function fields(string $blob): ?array
    {
        $out = [];
        $offset = 0;
        $n = strlen($blob);
        while ($offset < $n) {
            if ($offset + 4 > $n) {
                return null;
            }
            $length = unpack('N', substr($blob, $offset, 4))[1];
            $offset += 4;
            if ($length > $n - $offset) {
                return null;
            }
            $out[] = substr($blob, $offset, $length);
            $offset += $length;
        }

        return $out;
    }

    private static function invalid(string $reason): ProblemException
    {
        return new ProblemException(422, 'ssh.key_invalid', ['reason' => $reason]);
    }
}
