<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Event;
use App\Entity\User;
use App\Entity\Webhook;
use App\Event\EventPublished;
use App\Event\Recipients;
use App\Notification\Delivery\DeliverWebhook;
use App\Notification\Delivery\SendNotificationMail;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Fans a published event out to e-mail (events with audiences) and outgoing webhooks (all events) as async messages.
 * Push is not implemented. Delivery is idempotent per (event, channel, recipient) in the handlers.
 */
#[AsEventListener]
final readonly class Dispatcher
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private Recipients $recipients,
    ) {
    }

    public function __invoke(EventPublished $published): void
    {
        $event = $published->event;
        try {
            $this->mails($event);
            $this->webhooks($event);
        } catch (\Throwable $e) { // a broken queue must never lose the event itself
            $this->logger->error('Dispatching event {id} failed: {message}', ['id' => $event->getId(), 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    private function mails(Event $event): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $rank = NotificationSettings::SEVERITIES[$event->getSeverity()] ?? 0;

        foreach ($this->recipients->of($event) as $user) {
            $settings = NotificationSettings::from($user->getNotificationSettings());
            $critical = $event->getSeverity() === 'critical';
            if (!$settings['email']['enabled'] || $rank < NotificationSettings::SEVERITIES[$settings['email']['minSeverity']]
                || !NotificationSettings::wants($settings, NotificationCategories::of($event->getKey()), 'email')
                || (!$critical && $settings['digest']['frequency'] !== 'off')) { // the digest command collects everything below critical
                continue;
            }
            $stamps = [];
            if ($event->getSeverity() !== 'critical' && ($until = QuietHours::endsAt($settings['quietHours'], $now)) !== null) {
                $stamps[] = new DelayStamp(max(0, ($until->getTimestamp() - $now->getTimestamp()) * 1000));
            }
            $this->bus->dispatch(new SendNotificationMail($event->getId(), $user->getId()), $stamps);
        }
    }

    /**
     * A platform-wide webhook is muted for a category when no operator wants the webhook channel for it (matrix of the notification settings);
     * subscription webhooks are not personal and always deliver.
     */
    private function webhookMuted(Event $event, Webhook $webhook): bool
    {
        if ($webhook->getSubscriptionId() !== null) {
            return false;
        }
        $category = NotificationCategories::of($event->getKey());
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if ($user->grants()->operator && NotificationSettings::wants(NotificationSettings::from($user->getNotificationSettings()), $category, 'webhook')) {
                return false;
            }
        }

        return true;
    }

    private function webhooks(Event $event): void
    {
        /** @var list<Webhook> $all */
        $all = $this->em->getRepository(Webhook::class)->findAll();
        foreach ($all as $webhook) {
            // Subscription webhooks see their own events, never operator-only ones
            $scoped = $webhook->getSubscriptionId() === null
                || ($webhook->getSubscriptionId() === $event->getSubscriptionId() && $event->getAudiences() !== ['operator']);
            if ($scoped && $webhook->accepts($event->getKey()) && !$this->webhookMuted($event, $webhook)) {
                $this->bus->dispatch(new DeliverWebhook($event->getId(), $webhook->getId()));
            }
        }
    }
}
