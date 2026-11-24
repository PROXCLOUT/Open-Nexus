<?php

declare(strict_types=1);

namespace App\Ai\Net;

/** A provider URL the control plane must not connect to (`ai.provider_url_forbidden`); `$reason` is for logs and tests only. */
final class UnsafeTarget extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('ai provider url forbidden: '.$reason);
    }
}
