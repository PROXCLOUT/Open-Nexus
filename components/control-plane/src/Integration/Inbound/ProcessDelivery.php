<?php

declare(strict_types=1);

namespace App\Integration\Inbound;

/** "Map this accepted delivery to an event": sent after the `202`, so the sender never waits for the mapping. */
final readonly class ProcessDelivery
{
    public function __construct(public string $deliveryId)
    {
    }
}
