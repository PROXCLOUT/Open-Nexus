<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

final class UnsafeWebhookUrl extends \RuntimeException
{
    /** @param string $reason scheme, host, unresolvable, private */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Webhook URL not allowed: '.$reason);
    }
}
