<?php

declare(strict_types=1);

namespace App\Integration\Inbound;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessDeliveryHandler
{
    public function __construct(private DeliveryProcessor $processor)
    {
    }

    public function __invoke(ProcessDelivery $message): void
    {
        $this->processor->process($message->deliveryId);
    }
}
