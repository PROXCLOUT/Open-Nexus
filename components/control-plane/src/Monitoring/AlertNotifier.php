<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Entity\AlertRule;
use App\Entity\Event;
use App\Entity\User;
use App\Entity\Webhook;
use App\Event\Recipients;
use App\Notification\Delivery\DeliverWebhook;
use App\Notification\Delivery\SendNotificationMail;
use App\Notification\QuietHours;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Delivers `alert.fired` / `alert.resolved` through the existing notification pipeline, but only to the channels of the rule (contracts/events.md):
 *
 * - `inbox`: the event carries the audience of the rule's owner (operators, or the customer and developers of the subscription), so the feed shows it;
 * - `email`: `SendNotificationMail` for the owner's recipients (or the one user whose address is the channel target);
 * - `webhook`: `DeliverWebhook` to the chosen existing webhook (signature, SSRF guard and retries are those of the webhook pipeline);
 * - `automation`: the event is the trigger; the automation engine is not part of this build, so there is nothing to deliver to yet.
 *
 * The generic dispatcher is not involved: it would mail every audience and every `*` webhook regardless of the channels. Quiet hours hold back
 * e-mail, webhook and automation (not the inbox) unless the rule is `critical` and `allowCritical` is on; test messages ignore them.
 */
final readonly class AlertNotifier
{
    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus, private Recipients $recipients)
    {
    }

    /**
     * @param array<string, scalar|null> $params
     * @param array<string, string>      $ids
     *
     * @return array{sent: list<string>, failed: list<array{channel: string, code: string}>, event: Event}
     */
    public function notify(AlertRule $rule, string $key, array $params, array $ids, \DateTimeImmutable $now, bool $test = false): array
    {
        $channels = $rule->getChannels();
        $types = array_column($channels, 'type');
        $audiences = $rule->subscriptionId() === null ? ['operator'] : ['customer', 'developer'];
        $severity = $key === 'alert.resolved' ? 'info' : $rule->getSeverity();
        $ids += array_filter(['alertRuleId' => $rule->getId(), 'customerId' => $rule->customerId() ?: null, 'subscriptionId' => $rule->subscriptionId()]);
        $params += $test ? ['test' => true] : [];
        $event = new Event(
            $key, $params, $severity, $ids,
            in_array('inbox', $types, true) ? ','.implode(',', $audiences).',' : '',
            isset($ids['incidentId']) ? '/incidents/'.$ids['incidentId'] : null,
            null, $ids['customerId'] ?? null, $ids['subscriptionId'] ?? null,
        );
        $this->em->persist($event);
        $this->em->flush();

        $held = !$test && $this->quiet($rule, $now);
        $sent = [];
        $failed = [];
        foreach ($channels as $channel) {
            $type = (string) $channel['type'];
            $target = isset($channel['target']) && $channel['target'] !== '' ? (string) $channel['target'] : null;
            if ($type === 'inbox') {
                $sent[] = 'inbox';
                continue;
            }
            if ($held) {
                continue;
            }
            $code = match ($type) {
                'email' => $this->email($event, $rule, $audiences, $target),
                'webhook' => $this->webhook($event, $rule, $target),
                default => 'feature.not_available', // automation: no engine yet
            };
            $code === null ? $sent[] = $type : $failed[] = ['channel' => $type, 'code' => $code];
        }

        return ['sent' => $sent, 'failed' => $failed, 'event' => $event];
    }

    /** @param list<string> $audiences */
    private function email(Event $event, AlertRule $rule, array $audiences, ?string $target): ?string
    {
        $probe = new Event($event->getKey(), [], $event->getSeverity(), [], ','.implode(',', $audiences).',', null, null, $event->getCustomerId(), $event->getSubscriptionId());
        $users = $this->recipients->of($probe);
        if ($target !== null) {
            $users = array_values(array_filter($users, static fn (User $u) => strcasecmp($u->getEmail(), $target) === 0));
        }
        if ($users === []) {
            return 'alert.no_recipient';
        }
        foreach ($users as $user) {
            $this->bus->dispatch(new SendNotificationMail($event->getId(), $user->getId()));
        }

        return null;
    }

    private function webhook(Event $event, AlertRule $rule, ?string $target): ?string
    {
        $webhook = $target === null ? null : $this->em->find(Webhook::class, $target);
        if ($webhook === null || ($webhook->getSubscriptionId() !== null && $webhook->getSubscriptionId() !== $rule->subscriptionId())) {
            return 'webhook.not_found';
        }
        $this->bus->dispatch(new DeliverWebhook($event->getId(), $webhook->getId()));

        return null;
    }

    /** Inside the quiet hours of the rule (and not a critical alert that rings through)? */
    public function quiet(AlertRule $rule, \DateTimeImmutable $now): bool
    {
        $quiet = $rule->getQuietHours();
        if ($quiet === null || ($quiet['enabled'] ?? false) !== true) {
            return false;
        }
        if ($rule->getSeverity() === 'critical' && ($quiet['allowCritical'] ?? true) !== false) {
            return false;
        }
        $zone = (string) ($quiet['timezone'] ?? 'UTC');
        try {
            $local = $now->setTimezone(new \DateTimeZone($zone));
            $end = QuietHours::endsAt(['start' => (string) $quiet['from'], 'end' => (string) $quiet['to'], 'timezone' => $zone], $now);
        } catch (\Exception) {
            return false;
        }
        if ($end === null) {
            return false;
        }
        $days = $quiet['days'] ?? [];
        if ($days === []) {
            return true;
        }
        // The window belongs to the day it starts on: after midnight in a window that spans midnight that is yesterday
        $startDay = $quiet['from'] > $quiet['to'] && $local->format('H:i') < $quiet['to'] ? $local->modify('-1 day') : $local;

        return in_array((int) $startDay->format('N'), $days, true);
    }
}
