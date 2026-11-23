<?php

declare(strict_types=1);

namespace App\Nexusd;

final class NexusdException extends \RuntimeException
{
    /** @param int $httpStatus 0 = transport error */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus = 0,
        string $message = '',
    ) {
        parent::__construct($message ?: $errorCode);
    }

    /** Transport problems and backend errors may heal; validation and conflicts will not. */
    public function isRetryable(): bool
    {
        return $this->httpStatus === 0 || $this->httpStatus >= 500;
    }
}
