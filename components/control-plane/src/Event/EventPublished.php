<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Event;

/** Symfony event fired for every platform event: notification delivery and webhooks listen; Phase 3 automations subscribe here. */
final readonly class EventPublished
{
    public function __construct(public Event $event)
    {
    }
}
