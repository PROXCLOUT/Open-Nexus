<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

use App\Entity\Delivery;
use App\Entity\Notification;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SendNotificationMailHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private NotificationMail $mail,
    ) {
    }

    public function __invoke(SendNotificationMail $message): void
    {
        $notification = $this->em->find(Notification::class, $message->notificationId);
        $user = $this->em->find(User::class, $message->userId);
        if ($notification === null || $user === null) {
            return;
        }
        if ($this->em->getRepository(Delivery::class)->findOneBy(['notificationId' => $notification->getId(), 'channel' => 'email', 'recipient' => $user->getId()])) {
            return; // redelivery of a mail already sent
        }

        $this->mailer->send($this->mail->build($notification, $user)); // throws on failure: Messenger retries
        $this->em->persist(new Delivery($notification->getId(), 'email', $user->getId()));
        $this->em->flush();
    }
}
