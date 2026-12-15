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
        /** @var array<string, mixed> the `params` nexusd sent with the error (stack errors name images and variables; never values) */
        public readonly array $params = [],
    ) {
        parent::__construct($message ?: $errorCode);
    }

    public const NOT_IMPLEMENTED = 'op.not_implemented';

    /** The backend of the node does not implement the operation (`op.not_implemented`, or `backend.error` with that marker in the message). */
    public function isNotImplemented(): bool
    {
        return $this->errorCode === self::NOT_IMPLEMENTED || ($this->errorCode === 'backend.error' && str_contains($this->getMessage(), 'not implemented'));
    }

    /** The error code to show: a missing backend feature is a clear status of its own, not a generic backend error. */
    public function publicCode(): string
    {
        return $this->isNotImplemented() ? self::NOT_IMPLEMENTED : $this->errorCode;
    }

    /** Transport problems and backend errors may heal; validation, conflicts and operations the backend does not have will not. */
    public function isRetryable(): bool
    {
        return !$this->isNotImplemented() && ($this->httpStatus === 0 || $this->httpStatus >= 500);
    }
}
