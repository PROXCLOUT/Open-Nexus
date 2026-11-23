<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Membership;
use App\Entity\Notification;
use App\Entity\User;
use App\Entity\Webhook;
use App\Notification\Delivery\DeliverWebhook;
use App\Notification\Delivery\SendNotificationMail;
use App\Security\Capabilities;
use App\Security\Role;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The one place where a stored Notification fans out to channels (e-mail, webhooks) as async messages.
 * Push is not implemented. Delivery is idempotent per (notification, channel, recipient) in the handlers.
 */
final readonly class Dispatcher
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function dispatch(Notification $notification): void
    {
        try {
            $this->mails($notification);
            $this->webhooks($notification);
        } catch (\Throwable $e) { // a broken queue must never lose the notification itself
            $this->logger->error('Dispatching notification {id} failed: {message}', ['id' => $notification->getId(), 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    private function mails(Notification $notification): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $rank = NotificationSettings::SEVERITIES[$notification->getSeverity()] ?? 0;

        foreach ($this->recipients($notification) as $user) {
            $settings = NotificationSettings::from($user->getNotificationSettings());
            if (!$settings['email']['enabled'] || $rank < NotificationSettings::SEVERITIES[$settings['email']['minSeverity']]) {
                continue;
            }
            $stamps = [];
            if ($notification->getSeverity() !== 'critical' && ($until = QuietHours::endsAt($settings['quietHours'], $now)) !== null) {
                $stamps[] = new DelayStamp(max(0, ($until->getTimestamp() - $now->getTimestamp()) * 1000));
            }
            $this->bus->dispatch(new SendNotificationMail($notification->getId(), $user->getId()), $stamps);
        }
    }

    private function webhooks(Notification $notification): void
    {
        /** @var list<Webhook> $all */
        $all = $this->em->getRepository(Webhook::class)->findAll();
        foreach ($all as $webhook) {
            // Project webhooks never see operator-only notifications
            $scoped = $webhook->getProjectId() === null || ($webhook->getProjectId() === $notification->getProjectId() && $notification->getAudience() !== 'operator');
            if ($scoped && $webhook->accepts($notification->getKey())) {
                $this->bus->dispatch(new DeliverWebhook($notification->getId(), $webhook->getId()));
            }
        }
    }

    /** @return list<User> operators for operator notices, project owners for customer notices, deployers for developer notices */
    private function recipients(Notification $notification): array
    {
        $dql = 'SELECT DISTINCT m, u FROM '.Membership::class.' m JOIN m.user u WHERE ';
        if ($notification->getAudience() === 'operator') {
            $query = $this->em->createQuery($dql.'m.project IS NULL AND m.role = :role')->setParameter('role', Role::Operator);
        } elseif ($notification->getProjectId() !== null) {
            $roles = array_filter(Role::cases(), static fn (Role $r) => $r !== Role::Operator && match ($notification->getAudience()) {
                'developer' => in_array('site.deploy', Capabilities::forRole($r), true),
                default => $r === Role::Owner,
            });
            $query = $this->em->createQuery($dql.'IDENTITY(m.project) = :project AND m.role IN (:roles)')
                ->setParameter('project', $notification->getProjectId())
                ->setParameter('roles', $roles);
        } else {
            return [];
        }

        $users = [];
        foreach ($query->getResult() as $membership) {
            $users[$membership->getUser()->getId()] = $membership->getUser();
        }

        return array_values($users);
    }
}
