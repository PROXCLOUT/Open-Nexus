<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Event;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** The one publisher of platform events: callers say what happened, severity/audiences/link come from the catalog. */
final readonly class Events
{
    public function __construct(private EntityManagerInterface $em, private EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * Records the event unless one with the same dedupe key exists, then announces it to all consumers.
     *
     * @param array<string, scalar|null> $params display values (names, versions), never sentences
     * @param array<string, string>      $ids    customerId, subscriptionId, serviceId, domainId, backupId, nodeId, …
     * @param list<string>|null          $audiences overrides the catalog (only `automation.message`)
     */
    public function publish(string $key, array $params = [], array $ids = [], ?string $dedupeKey = null, ?string $severity = null, ?array $audiences = null): ?Event
    {
        EventCatalog::has($key) || throw new \LogicException("Unknown event '{$key}': add it to EventCatalog and contracts/events.md");
        if ($dedupeKey !== null && $this->em->getRepository(Event::class)->findOneBy(['dedupeKey' => $dedupeKey])) {
            return null;
        }

        $audiences ??= EventCatalog::audiences($key); // the automation step `notify` narrows the audience and sets the severity itself
        $event = new Event(
            $key,
            $params,
            $severity ?? EventCatalog::severity($key),
            $ids,
            $audiences === [] ? '' : ','.implode(',', $audiences).',',
            EventCatalog::link($key, $ids),
            $dedupeKey,
            $ids['customerId'] ?? null,
            $ids['subscriptionId'] ?? null,
        );
        $this->em->persist($event);
        $this->em->flush();

        $this->dispatcher->dispatch(new EventPublished($event));

        return $event;
    }
}
