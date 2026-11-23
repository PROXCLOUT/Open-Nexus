<?php

declare(strict_types=1);

namespace App\Api;

/** Becomes an RFC 9457 problem+json response with a stable, translatable `code`. */
final class ProblemException extends \RuntimeException
{
    /** @param array<string, scalar|null> $params */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly array $params = [],
    ) {
        parent::__construct($errorCode);
    }

    public static function notFound(string $code): self
    {
        return new self(404, $code);
    }

    /** @param array<string, scalar|null> $params */
    public static function conflict(string $code, array $params = []): self
    {
        return new self(409, $code, $params);
    }

    public static function invalid(string $field, string $reason): self
    {
        return new self(422, 'validation.failed', ['field' => $field, 'reason' => $reason]);
    }
}
