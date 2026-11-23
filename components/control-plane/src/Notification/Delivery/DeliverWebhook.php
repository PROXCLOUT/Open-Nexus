<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

/** Async: POST one notification to one webhook as a CloudEvent. Retried by Messenger. */
final readonly class DeliverWebhook
{
    public function __construct(public string $notificationId, public string $webhookId)
    {
    }
}
