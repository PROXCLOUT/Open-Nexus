<?php

declare(strict_types=1);

namespace App\Integration\Net;

/** A target an integration must not connect to (`integration.url_forbidden`); `$reason` is for logs, tests and the diagnosis only. */
final class UnsafeEgress extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('integration target forbidden: '.$reason);
    }
}
