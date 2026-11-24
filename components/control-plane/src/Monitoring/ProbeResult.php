<?php

declare(strict_types=1);

namespace App\Monitoring;

/** What a check yields: success, timing, status code, an error key from `MonitorResult::ERRORS` and, for certificates, the days left. Never a body. */
final readonly class ProbeResult
{
    public function __construct(
        public bool $ok,
        public ?int $responseMs = null,
        public ?int $statusCode = null,
        public ?string $errorKey = null,
        public ?int $tlsDaysLeft = null,
    ) {
    }

    public static function failed(string $errorKey, ?int $responseMs = null, ?int $statusCode = null, ?int $tlsDaysLeft = null): self
    {
        return new self(false, $responseMs, $statusCode, $errorKey, $tlsDaysLeft);
    }
}
