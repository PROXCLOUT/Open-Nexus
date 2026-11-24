<?php

declare(strict_types=1);

namespace App\Integration\Net;

/** An outbound call did not work. Only the code (an i18n key) and scalar parameters leave this class, never text of the external system. */
final class OutboundFailure extends \RuntimeException
{
    /** @param array<string, scalar|null> $params */
    public function __construct(public readonly string $errorCode, public readonly array $params = [], public readonly bool $retryable = false)
    {
        parent::__construct($errorCode);
    }
}
