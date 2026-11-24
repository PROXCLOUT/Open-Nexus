<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\HttpFoundation\Request;

/**
 * Typed access to a JSON request body. This is the one validation approach of the API:
 * every accessor either returns a value of the asked type or throws a 422 `validation.failed` problem.
 */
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
        // A service account never confirms a plan itself: a human decides (ADR-0013 no. 6, like MCP)
        if (($data['confirm'] ?? false) === true && $request->attributes->get('_service_account') !== null) {
            throw new ProblemException(403, 'serviceaccount.human_approval_required');
        }

        return new self($data);
    }

    /** @param array<string, mixed> $data an already decoded object (e.g. a nested part of a body) */
    public static function of(array $data): self
    {
        return new self($data);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->data;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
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

    public function email(string $key): string
    {
        $value = mb_strtolower($this->string($key, 3, 255));

        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : throw ProblemException::invalid($key, 'e-mail address');
    }

    public function int(string $key, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
    {
        return $this->optionalInt($key, $min, $max) ?? throw ProblemException::invalid($key, 'required');
    }

    public function optionalInt(string $key, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw ProblemException::invalid($key, "integer {$min}-{$max}");
        }

        return $value;
    }

    public function optionalBool(string $key): ?bool
    {
        $value = $this->data[$key] ?? null;

        return $value === null ? null : (is_bool($value) ? $value : throw ProblemException::invalid($key, 'boolean'));
    }

    /** @return array<string, mixed>|null a nested JSON object */
    public function optionalObject(string $key): ?array
    {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : throw ProblemException::invalid($key, 'object');
    }

    /** @return array<string, mixed> */
    public function object(string $key): array
    {
        return $this->optionalObject($key) ?? throw ProblemException::invalid($key, 'required');
    }

    /** @return list<mixed> a nested JSON list with the given bounds */
    public function optionalList(string $key, int $min = 0, int $max = 1000): ?array
    {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
            throw ProblemException::invalid($key, "list of {$min}-{$max} items");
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
