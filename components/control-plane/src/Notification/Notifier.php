<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Notification;
use Doctrine\ORM\EntityManagerInterface;

final readonly class Notifier
{
    public function __construct(private EntityManagerInterface $em, private Dispatcher $dispatcher)
    {
    }

    /**
     * Creates the notification unless one with the same dedupe key exists.
     *
     * @param array<string, scalar|null> $params
     */
    public function notify(
        string $key,
        array $params,
        string $severity,
        string $audience,
        ?string $projectId = null,
        ?string $link = null,
        ?string $dedupeKey = null,
    ): ?Notification {
        if ($dedupeKey !== null && $this->em->getRepository(Notification::class)->findOneBy(['dedupeKey' => $dedupeKey])) {
            return null;
        }
        $notification = new Notification($key, $params, $severity, $audience, $projectId, $link, $dedupeKey);
        $this->em->persist($notification);
        $this->em->flush();

        $this->dispatcher->dispatch($notification);

        return $notification;
    }
}
