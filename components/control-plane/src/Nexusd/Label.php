<?php

declare(strict_types=1);

namespace App\Nexusd;

/** The display label that travels to nexusd with a cell or workload (`^[A-Za-z0-9 ._-]{0,64}$`): never an address, only for lists and logs. */
final class Label
{
    public static function of(string ...$parts): string
    {
        return substr(trim(preg_replace('/[^A-Za-z0-9 ._-]/', '', implode(' - ', $parts)) ?? ''), 0, 64);
    }
}
