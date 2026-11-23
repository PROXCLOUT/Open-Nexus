<?php

declare(strict_types=1);

namespace App\Hosting\Certificate;

use App\Api\ProblemException;

/** Checks an uploaded certificate (chain plus private key) before it goes to the edge: `422 certificate.invalid` with `params.reason`. The key is only read, never kept. */
final class CertificatePem
{
    /**
     * @return array{notBefore: \DateTimeImmutable, notAfter: \DateTimeImmutable, fingerprint: string}
     *
     * @throws ProblemException 422 certificate.invalid (`key_mismatch`, `hostname_mismatch`, `expired`, `chain_incomplete`, `format`)
     */
    public static function check(string $hostname, string $certificatePem, string $privateKeyPem, string $issuer, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $certificatePem, $blocks);
        $chain = $blocks[0];
        $chain === [] && throw self::invalid('format');
        $leaf = @openssl_x509_read($chain[0]);
        $info = $leaf === false ? false : openssl_x509_parse($leaf);
        $info === false && throw self::invalid('format');

        $key = @openssl_pkey_get_private($privateKeyPem);
        ($key === false || !openssl_x509_check_private_key($leaf, $key)) && throw self::invalid('key_mismatch');
        self::matches($hostname, $info) || throw self::invalid('hostname_mismatch');
        $notBefore = (new \DateTimeImmutable('@'.$info['validFrom_time_t']));
        $notAfter = (new \DateTimeImmutable('@'.$info['validTo_time_t']));
        $notAfter <= $now && throw self::invalid('expired');
        $selfSigned = ($info['issuer'] ?? null) === ($info['subject'] ?? null);
        $issuer === 'custom' && !$selfSigned && count($chain) < 2 && throw self::invalid('chain_incomplete');

        return ['notBefore' => $notBefore, 'notAfter' => $notAfter, 'fingerprint' => openssl_x509_fingerprint($leaf, 'sha256') ?: ''];
    }

    /** @param array<string, mixed> $info */
    private static function matches(string $hostname, array $info): bool
    {
        $names = [];
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $san) {
            if (str_starts_with($san = trim($san), 'DNS:')) {
                $names[] = strtolower(substr($san, 4));
            }
        }
        $names[] = strtolower((string) ($info['subject']['CN'] ?? ''));
        foreach ($names as $name) {
            if ($name === $hostname || str_starts_with($name, '*.') && !str_starts_with($hostname, '*.') && substr_count($name, '.') === substr_count($hostname, '.') && str_ends_with($hostname, substr($name, 1))) {
                return true;
            }
        }

        return false;
    }

    private static function invalid(string $reason): ProblemException
    {
        return new ProblemException(422, 'certificate.invalid', ['reason' => $reason]);
    }
}
