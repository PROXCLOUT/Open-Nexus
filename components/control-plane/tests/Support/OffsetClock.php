<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Clock\ClockInterface;

/** The real time plus an offset the test sets: "ten minutes later" without waiting. */
final class OffsetClock implements ClockInterface
{
    public int $offsetSeconds = 0;

    public function now(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable())->modify("{$this->offsetSeconds} seconds");
    }
}
