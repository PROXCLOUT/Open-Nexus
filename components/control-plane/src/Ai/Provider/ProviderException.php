<?php

declare(strict_types=1);

namespace App\Ai\Provider;

/** A provider call failed: `ai.provider_unreachable` (network, timeout, 5xx, bad answer, too large), `ai.provider_auth_failed` (401/403) or `ai.provider_url_forbidden` (SSRF guard). */
final class ProviderException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }

    /** status of the provider status column for a failed check */
    public function status(): string
    {
        return $this->errorCode === 'ai.provider_auth_failed' ? 'auth_failed' : 'unreachable';
    }
}
