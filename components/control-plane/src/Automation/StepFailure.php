<?php

declare(strict_types=1);

namespace App\Automation;

/** A step could not do its work. `retryable` failures (timeouts, 5xx, an unreachable provider) are tried again with back-off, the rest ends the step at once. */
final class StepFailure extends \RuntimeException
{
    /** @param array<string, scalar|null> $params */
    public function __construct(public readonly string $errorCode, public readonly array $params = [], public readonly bool $retryable = false)
    {
        parent::__construct($errorCode);
    }
}
