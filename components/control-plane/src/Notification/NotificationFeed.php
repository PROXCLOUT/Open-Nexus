<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Event;
use App\Entity\NotificationRead;
use App\Entity\User;
use App\Event\Recipients;
use Doctrine\ORM\EntityManagerInterface;

/** Who sees which notification (events with audiences), and read state per user. */
final readonly class NotificationFeed
{
    /** The newest events considered per user */
    private const WINDOW = 500;

    public function __construct(private EntityManagerInterface $em, private Recipients $recipients)
    {
    }

    /** @return list<array<string, mixed>> newest first */
    public function for(User $user, bool $unreadOnly = false, ?string $subscriptionId = null, ?string $severity = null, ?string $category = null): array
    {
        $readAt = $this->readTimes($user);
        $settings = NotificationSettings::from($user->getNotificationSettings());
        $result = [];
        foreach ($this->visible($user) as [$event, $audience]) {
            $read = $readAt[$event->getId()] ?? $event->getResolvedAt();
            $family = NotificationCategories::of($event->getKey());
            if (($subscriptionId === null || $event->getSubscriptionId() === $subscriptionId) && (!$unreadOnly || $read === null)
                && ($severity === null || $event->getSeverity() === $severity) && ($category === null || $family === $category)
                && NotificationSettings::wants($settings, $family, 'panel', $event->getSeverity())) {
                $result[] = $event->toNotification($audience, $read);
            }
        }

        return $result;
    }

    public function unreadCount(User $user): int
    {
        return count($this->for($user, true));
    }

    /** Marks everything the filters match as read; returns how many were unread before. */
    public function markAllRead(User $user, ?string $subscriptionId = null, ?string $severity = null, ?string $category = null): int
    {
        $unread = $this->for($user, true, $subscriptionId, $severity, $category);
        foreach ($unread as $notification) {
            $this->em->persist(new NotificationRead($notification['id'], $user->getId()));
        }
        $unread === [] || $this->em->flush();

        return count($unread);
    }

    public function markRead(User $user, string $eventId): bool
    {
        foreach ($this->visible($user) as [$event]) {
            if ($event->getId() === $eventId) {
                if (!isset($this->readTimes($user)[$eventId])) {
                    $this->em->persist(new NotificationRead($eventId, $user->getId()));
                    $this->em->flush();
                }

                return true;
            }
        }

        return false;
    }

    /** @return list<array{Event, string}> events addressed to the user with the audience that applies */
    private function visible(User $user): array
    {
        $grants = $user->grants();
        $qb = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')->where("e.audienceList <> ''");
        if (!$grants->operator) {
            $qb->andWhere('e.customerId IN (:customers) OR e.subscriptionId IN (:subscriptions)')
                ->setParameter('customers', array_keys($grants->customers) ?: [''])
                ->setParameter('subscriptions', array_keys($grants->subscriptions) ?: ['']);
        }
        $events = $qb->orderBy('e.createdAt', 'DESC')->addOrderBy('e.id', 'DESC')->setMaxResults(self::WINDOW)->getQuery()->getResult();

        $visible = [];
        foreach ($events as $event) {
            if (($audience = $this->recipients->audienceFor($user, $event)) !== null) {
                $visible[] = [$event, $audience];
            }
        }

        return $visible;
    }

    /** @return array<string, \DateTimeImmutable> */
    private function readTimes(User $user): array
    {
        $rows = $this->em->createQuery('SELECT r.eventId AS id, r.readAt AS at FROM '.NotificationRead::class.' r WHERE r.userId = :u')
            ->setParameter('u', $user->getId())->getArrayResult();

        return array_column($rows, 'at', 'id');
    }
}
