<?php

declare(strict_types=1);

namespace App\Automation;

use App\Entity\Automation;
use App\Event\EventPublished;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Trigger `event`: every platform event is offered to the enabled automations that listen for it (contracts/events.md).
 * A subscription's automation only sees events of its own subscription, a platform automation sees all. An automation never starts from an
 * event it caused itself (`ids.automationId`), and the recursion depth of events caused by automations is carried along (`params.depth`).
 */
#[AsEventListener]
final readonly class EventTrigger
{
    public function __construct(private EntityManagerInterface $em, private Engine $engine, private LoggerInterface $logger)
    {
    }

    public function __invoke(EventPublished $published): void
    {
        $event = $published->event;
        $data = [...$event->getIds(), ...$event->getParams(), 'severity' => $event->getSeverity()]; // `trigger.params`: ids and params, params win
        try {
            foreach (array_merge(
                $this->em->getRepository(Automation::class)->findBy(['triggerType' => 'event', 'enabled' => true]),
                str_starts_with($event->getKey(), 'integration.') ? $this->em->getRepository(Automation::class)->findBy(['triggerType' => 'integration_route', 'enabled' => true]) : [],
            ) as $automation) {
                if (!$this->matches($automation, $event->getKey(), $event->getSubscriptionId(), $event->getIds()['automationId'] ?? null, $data)) {
                    continue;
                }
                $this->engine->start($automation, $automation->getTriggerType() === 'integration_route' ? 'integration_route' : 'event', $event->getKey(), $data, 'event:'.$event->getId().':'.$automation->getId(), (int) ($data['depth'] ?? 0));
            }
        } catch (\Throwable $e) { // a broken automation must never break the code that published the event
            $this->logger->error('Automation trigger for {key} failed: {message}', ['key' => $event->getKey(), 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /** @param array<string, mixed> $data */
    private function matches(Automation $automation, string $key, ?string $subscriptionId, ?string $causedBy, array $data): bool
    {
        $trigger = $automation->getTrigger();
        if ($causedBy === $automation->getId()) {
            return false;
        }
        if (!$automation->isPlatform() && $automation->subscriptionId() !== $subscriptionId) {
            return false;
        }
        $pattern = ($trigger['type'] ?? '') === 'integration_route' ? 'integration.'.($trigger['integrationKey'] ?? '').'.'.($trigger['routeKey'] ?? '') : (string) ($trigger['pattern'] ?? '');
        $keyMatches = $pattern === '*' || $pattern === $key || (str_ends_with($pattern, '.*') && str_starts_with($key, substr($pattern, 0, -1)));
        if (!$keyMatches) {
            return false;
        }
        foreach ($trigger['filter'] ?? [] as $name => $expected) {
            if (!array_key_exists($name, $data) || (string) $data[$name] !== (is_bool($expected) ? ($expected ? '1' : '') : (string) $expected)) {
                return false;
            }
        }

        return true;
    }
}
