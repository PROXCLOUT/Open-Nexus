<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\HttpFoundation\Request;

/** Typed access to a JSON request body; invalid input becomes a 422 problem. */
final readonly class Body
{
    /** @param array<string, mixed> $data */
    private function __construct(private array $data)
    {
    }

    public static function from(Request $request): self
    {
        $raw = $request->getContent();
        if ($raw === '') {
            return new self([]);
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw new ProblemException(400, 'request.invalid_json');
        }

        return new self($data);
    }

    public function confirmed(): bool
    {
        return ($this->data['confirm'] ?? false) === true;
    }

    public function string(string $key, int $min = 1, int $max = 255): string
    {
        return $this->optionalString($key, $min, $max) ?? throw ProblemException::invalid($key, 'required');
    }

    public function optionalString(string $key, int $min = 1, int $max = 255): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw ProblemException::invalid($key, 'string');
        }
        $value = trim($value);
        if (mb_strlen($value) < $min || mb_strlen($value) > $max) {
            throw ProblemException::invalid($key, "length {$min}-{$max}");
        }

        return $value;
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T|null
     */
    public function optionalEnum(string $key, string $enum): ?\BackedEnum
    {
        $value = $this->optionalString($key);

        return $value === null ? null : ($enum::tryFrom($value) ?? throw ProblemException::invalid($key, 'one of: '.implode(', ', array_column($enum::cases(), 'value'))));
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T
     */
    public function enum(string $key, string $enum): \BackedEnum
    {
        return $this->optionalEnum($key, $enum) ?? throw ProblemException::invalid($key, 'required');
    }
}
