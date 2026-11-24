<?php

declare(strict_types=1);

namespace App\Integration\Subscription;

use App\Entity\Integration;
use App\Entity\IntegrationSubscription;
use App\Event\EventPublished;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Event subscriptions (OpenNexus to the external system): every platform event is offered to the enabled subscriptions of enabled integrations;
 * matching ones are queued. Loop protection: the own events of an integration (`integration.<key>.*`) never leave through it.
 */
#[AsEventListener]
final readonly class SubscriptionListener
{
    private const RANK = ['info' => 0, 'warning' => 1, 'critical' => 2];

    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus, private LoggerInterface $logger)
    {
    }

    public function __invoke(EventPublished $published): void
    {
        $event = $published->event;
        try {
            foreach ($this->em->getRepository(IntegrationSubscription::class)->findBy(['enabled' => true]) as $sub) {
                $integration = $this->em->find(Integration::class, $sub->integrationId);
                if ($integration === null || !$integration->enabled || str_starts_with($event->getKey(), 'integration.'.$integration->key.'.')) {
                    continue;
                }
                $this->matches($sub->def, $event->getKey(), $event->getSeverity(), $event->getIds(), $event->getParams()) && $this->bus->dispatch(new DeliverSubscription($sub->id, $event->getId()));
            }
        } catch (\Throwable $e) { // an external system must never break the code that published the event
            $this->logger->error('Integration subscriptions for {key} failed: {message}', ['key' => $event->getKey(), 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * @param array<string, mixed> $def
     * @param array<string, string> $ids
     * @param array<string, mixed> $params
     */
    public function matches(array $def, string $key, string $severity, array $ids, array $params): bool
    {
        $pattern = (string) $def['eventPattern'];
        if (!($pattern === '*' || $pattern === $key || (str_ends_with($pattern, '.*') && str_starts_with($key, substr($pattern, 0, -1))))) {
            return false;
        }
        $filter = (array) ($def['filter'] ?? []);
        if (isset($filter['customerId']) && ($ids['customerId'] ?? null) !== $filter['customerId'] || isset($filter['subscriptionId']) && ($ids['subscriptionId'] ?? null) !== $filter['subscriptionId']) {
            return false;
        }
        if ((self::RANK[$severity] ?? 0) < (self::RANK[$filter['minSeverity'] ?? 'info'] ?? 0)) {
            return false;
        }
        foreach ((array) ($filter['params'] ?? []) as $name => $expected) {
            if (!array_key_exists($name, $params) || (string) $params[$name] !== (is_bool($expected) ? ($expected ? '1' : '') : (string) $expected)) {
                return false;
            }
        }

        return true;
    }
}
