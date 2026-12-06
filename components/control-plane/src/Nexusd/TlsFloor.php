<?php

declare(strict_types=1);

namespace App\Nexusd;

/**
 * TLS floor for HTTP clients (hardening review HP-01..HP-06, item K-11).
 *
 * Endpoints that are ours on both ends (nexusd on a worker node, the stream relay behind our edge) are reached with TLS 1.3 at least
 * (curl: CURL_SSLVERSION_TLSv1_3 as minimum). Everything external (update feed on GitHub, Cloudflare API, Stripe, AI providers,
 * customer webhooks, ACME) stays at TLS 1.2 as minimum: those peers are not ours and must not break; the key exchange
 * group (X25519MLKEM768 on OpenSSL 3.5) is negotiated by the library and offered by default.
 */
final class TlsFloor
{
    /**
     * @return array{crypto_method?: int}
     */
    public static function ownEndpoint(string $url): array
    {
        return str_starts_with(strtolower($url), 'https://') ? ['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT] : [];
    }

    /**
     * @return array{crypto_method: int}
     */
    public static function external(): array
    {
        return ['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT];
    }
}
