<?php

declare(strict_types=1);

namespace App\Entity;

use Symfony\Component\Uid\Ulid;

final class Wire
{
    public static function id(): string
    {
        return (string) new Ulid();
    }

    public static function iso(?\DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sp');
    }

    /** Empty arrays must serialize as `{}`, not `[]` */
    public static function object(array $params): array|\stdClass
    {
        return $params === [] ? new \stdClass() : $params;
    }
}
