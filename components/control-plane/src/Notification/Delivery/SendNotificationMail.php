<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

/** Async: mail one notification to one user, in the user's language. */
final readonly class SendNotificationMail
{
    public function __construct(public string $notificationId, public string $userId)
    {
    }
}
