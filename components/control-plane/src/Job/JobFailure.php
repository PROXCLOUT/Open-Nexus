<?php

declare(strict_types=1);

namespace App\Job;

final class JobFailure extends \RuntimeException
{
    /** @param array<string, scalar|null> $params */
    public function __construct(
        public readonly string $errorCode,
        public readonly array $params = [],
        public readonly bool $retryable = false,
    ) {
        parent::__construct($errorCode);
    }

    /** The subscription's cell is not there yet (still provisioning): try again later. */
    public static function notReady(): self
    {
        return new self('subscription.not_ready', retryable: true);
    }
}
