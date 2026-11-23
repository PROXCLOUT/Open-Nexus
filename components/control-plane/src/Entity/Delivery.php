<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A delivered notification; the unique key makes delivery idempotent per (notification, channel, recipient). */
#[ORM\Entity]
#[ORM\Table(name: 'notification_deliveries')]
#[ORM\UniqueConstraint(columns: ['notification_id', 'channel', 'recipient'])]
class Delivery
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $deliveredAt;

    public function __construct(
        #[ORM\Column(length: 26)]
        private string $notificationId,
        /** email, webhook */
        #[ORM\Column(length: 20)]
        private string $channel,
        /** user id or webhook id */
        #[ORM\Column(length: 26)]
        private string $recipient,
    ) {
        $this->id = Wire::id();
        $this->deliveredAt = new \DateTimeImmutable();
    }
}
