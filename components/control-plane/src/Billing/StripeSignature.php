<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;

/**
 * Verifies the `Stripe-Signature` header: `t=<unix>,v1=<hex hmac-sha256 of "t.rawBody">[,v1=...]`.
 * Compared in constant time against every valid secret (rotation), timestamp tolerance 5 minutes in both directions.
 */
final class StripeSignature
{
    public const TOLERANCE_SECONDS = 300;

    /**
     * @param list<string> $secrets
     *
     * @throws ProblemException 401 billing.webhook_signature_invalid | billing.webhook_timestamp_stale
     */
    public static function verify(string $payload, string $header, array $secrets, int $now): void
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $timestamp = (int) $v;
            } elseif ($k === 'v1' && preg_match('/^[0-9a-f]{64}$/', $v) === 1) {
                $signatures[] = $v;
            }
        }
        if ($timestamp === null || $signatures === [] || $secrets === []) {
            throw new ProblemException(401, 'billing.webhook_signature_invalid');
        }
        $matched = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
            foreach ($signatures as $candidate) {
                $matched = hash_equals($expected, $candidate) || $matched; // no early exit: constant time over all
            }
        }
        $matched || throw new ProblemException(401, 'billing.webhook_signature_invalid');
        abs($now - $timestamp) <= self::TOLERANCE_SECONDS || throw new ProblemException(401, 'billing.webhook_timestamp_stale');
    }
}
