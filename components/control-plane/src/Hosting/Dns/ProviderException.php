<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Api\ProblemException;

/**
 * A failed call to a DNS provider API. The message is always a problem code (`dns.provider_auth_failed`, `dns.provider_unreachable`,
 * `dns.provider_rate_limited`, `dns.provider_rejected`, `dns.zone_not_at_provider`), never text of the provider: customers must not see technical details.
 * `providerCode` is the numeric error code of the provider (e.g. Cloudflare 1004), safe to show to operators.
 */
final class ProviderException extends \RuntimeException
{
    public function __construct(string $code, public readonly ?int $providerCode = null)
    {
        parent::__construct($code);
    }

    /** Worth trying again later (outage, rate limit) */
    public function retryable(): bool
    {
        return in_array($this->getMessage(), ['dns.provider_unreachable', 'dns.provider_rate_limited'], true);
    }

    public function toProblem(): ProblemException
    {
        return match ($this->getMessage()) {
            'dns.provider_auth_failed', 'dns.zone_not_at_provider', 'dns.provider_rejected' => new ProblemException(422, $this->getMessage()),
            default => new ProblemException(502, 'dns.provider_unreachable'),
        };
    }
}
