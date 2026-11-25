<?php

declare(strict_types=1);

namespace App\Situation;

use App\Api\ProblemException;
use Symfony\Component\HttpFoundation\Request;

/** The period of a situation query: `range` (1h, 24h, 7d, 30d) or `from` and `to`; at most 30 days. */
final readonly class Period
{
    public const RANGES = ['1h' => 3600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    public function __construct(public int $from, public int $to, public string $label)
    {
    }

    /** @param list<string> $allowed ranges the operation accepts */
    public static function from(Request $request, ?int $now = null, array $allowed = ['1h', '24h', '7d', '30d'], string $default = '24h'): self
    {
        $now ??= time();
        $time = static function (string $name) use ($request): ?int {
            $raw = $request->query->get($name);
            if (!is_string($raw) || $raw === '') {
                return null;
            }

            return (\DateTimeImmutable::createFromFormat(DATE_ATOM, $raw) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $raw) ?: throw ProblemException::invalid($name, 'date-time'))->getTimestamp();
        };
        $from = $time('from');
        $to = $time('to');
        if ($from !== null || $to !== null) {
            $to ??= $now;
            $from ??= $to - 86400;
            ($from < $to && $to - $from <= self::RANGES['30d']) || throw ProblemException::invalid('from', 'a period of at most 30 days');

            return new self($from, $to, 'custom');
        }
        $range = $request->query->get('range', $default);
        is_string($range) && in_array($range, $allowed, true) || throw ProblemException::invalid('range', 'one of '.implode(', ', $allowed));

        return new self($now - self::RANGES[$range], $now, $range);
    }

    public static function ofRange(string $range, ?int $now = null): self
    {
        isset(self::RANGES[$range]) || throw ProblemException::invalid('range', 'one of 1h, 24h, 7d, 30d');
        $now ??= time();

        return new self($now - self::RANGES[$range], $now, $range);
    }

    /** Seconds of one timeline bucket: about 12 to 30 points */
    public function step(): int
    {
        $span = $this->to - $this->from;

        return match (true) {
            $span <= 3600 => 300,
            $span <= 86400 => 3600,
            $span <= 604800 => 21600,
            default => 86400,
        };
    }
}
