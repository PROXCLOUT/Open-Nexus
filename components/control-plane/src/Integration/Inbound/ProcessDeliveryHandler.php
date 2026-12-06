<?php

declare(strict_types=1);

namespace App\Integration\Inbound;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessDeliveryHandler
{
    public function __construct(private DeliveryProcessor $processor, private \App\Module\Modules $modules)
    {
    }

    public function __invoke(ProcessDelivery $message): void
    {
        if (!$this->modules->enabled(\App\Module\Modules::INTEGRATIONS)) {
            return; // switched off after the delivery was queued: nothing is processed (HP-10)
        }
        $this->processor->process($message->deliveryId);
    }
}
