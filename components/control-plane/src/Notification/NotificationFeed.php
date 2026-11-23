<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Notification;
use App\Entity\NotificationRead;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Who sees which notification, and read state per user. */
final readonly class NotificationFeed
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<array<string, mixed>> newest first */
    public function for(User $user, bool $unreadOnly = false): array
    {
        $readAt = $this->readTimes($user);
        $result = [];
        foreach ($this->visible($user) as $notification) {
            $read = $readAt[$notification->getId()] ?? $notification->getResolvedAt();
            if (!$unreadOnly || $read === null) {
                $result[] = $notification->toArray($read);
            }
        }

        return $result;
    }

    public function markRead(User $user, string $notificationId): bool
    {
        foreach ($this->visible($user) as $notification) {
            if ($notification->getId() === $notificationId) {
                if (!isset($this->readTimes($user)[$notificationId])) {
                    $this->em->persist(new NotificationRead($notificationId, $user->getId()));
                    $this->em->flush();
                }

                return true;
            }
        }

        return false;
    }

    /** @return list<Notification> audience and project are filtered in the query, so the limit only cuts what the user may see */
    private function visible(User $user): array
    {
        $all = $user->projects();
        $deployable = array_filter($all, static fn ($p) => $user->isGranted('site.deploy', $p));
        $ids = static fn (array $projects) => array_values(array_map(static fn ($p) => $p->getId(), $projects)) ?: [''];

        return $this->em->createQueryBuilder()
            ->select('n')->from(Notification::class, 'n')
            ->where("(n.audience = 'developer' AND n.projectId IN (:developer)) OR (n.audience NOT IN ('developer', 'operator') AND n.projectId IN (:member))".($user->isGranted('system.read') ? " OR n.audience = 'operator'" : ''))
            ->setParameter('developer', $ids($deployable))
            ->setParameter('member', $ids($all))
            ->orderBy('n.createdAt', 'DESC')->addOrderBy('n.id', 'DESC')
            ->setMaxResults(200)
            ->getQuery()->getResult();
    }

    /** @return array<string, \DateTimeImmutable> */
    private function readTimes(User $user): array
    {
        $rows = $this->em->createQuery('SELECT r.notificationId AS id, r.readAt AS at FROM '.NotificationRead::class.' r WHERE r.userId = :u')
            ->setParameter('u', $user->getId())->getArrayResult();

        return array_column($rows, 'at', 'id');
    }
}
