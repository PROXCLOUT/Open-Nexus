<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'notification_reads')]
#[ORM\UniqueConstraint(columns: ['notification_id', 'user_id'])]
class NotificationRead
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $readAt;

    public function __construct(
        #[ORM\Column(length: 26)]
        private string $notificationId,
        #[ORM\Column(length: 26)]
        private string $userId,
    ) {
        $this->id = Wire::id();
        $this->readAt = new \DateTimeImmutable();
    }
}
