<?php

declare(strict_types=1);

namespace App\Integration\Subscription;

/** "Send this event to the external system for this subscription": idempotent per (event, subscription). */
final readonly class DeliverSubscription
{
    public function __construct(public string $subscriptionId, public string $eventId)
    {
    }
}
