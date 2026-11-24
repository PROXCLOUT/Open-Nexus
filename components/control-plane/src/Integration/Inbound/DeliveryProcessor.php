<?php

declare(strict_types=1);

namespace App\Integration\Inbound;

use App\Audit\Audit;
use App\Entity\Integration;
use App\Entity\IntegrationDelivery;
use App\Entity\IntegrationRoute;
use App\Event\Events;
use App\Integration\ExternalRefs;
use App\Integration\JsonPath;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The second half of an inbound request: mapping into an event (contracts/integrations.md, section 3, step 9). Parameters are pulled with JSONPath
 * (nothing is evaluated), required ones are checked, external identifiers are resolved into OpenNexus ids, then the event
 * `integration.<integrationKey>.<routeKey>` is published, which automations (`event` and `integration_route` triggers) pick up.
 */
final readonly class DeliveryProcessor
{
    /** event id key per resource type; the resource also names its parents */
    private const ID_KEYS = ['customer' => 'customerId', 'subscription' => 'subscriptionId', 'project' => 'projectId', 'service' => 'serviceId', 'domain' => 'domainId'];

    public function __construct(
        private EntityManagerInterface $em,
        private Events $events,
        private ExternalRefs $refs,
        private Secrets $secrets,
        private Audit $audit,
    ) {
    }

    public function process(string $deliveryId): void
    {
        $delivery = $this->em->find(IntegrationDelivery::class, $deliveryId);
        if ($delivery === null || $delivery->status !== 'received') {
            return;
        }
        $integration = $this->em->find(Integration::class, $delivery->integrationId);
        $route = $integration === null ? null : $this->em->getRepository(IntegrationRoute::class)->findOneBy(['integrationId' => $integration->id, 'key' => $delivery->routeKey]);
        if ($integration === null || $route === null) {
            return;
        }
        $started = hrtime(true);
        $body = $delivery->rawEnc === null ? null : json_decode($this->secrets->decrypt($delivery->rawEnc), true);
        $mapping = $route->def['mapping'];
        $fail = function (string $code, array $params) use ($delivery, $integration, $route): void {
            $delivery->status = 'failed';
            $delivery->error = ['code' => $code, 'params' => $params === [] ? new \stdClass() : $params];
            $this->em->flush();
            $this->audit->log('integration.delivery.failed', ['actor' => 'extension:int_'.$integration->key, 'category' => 'extension', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['route' => $route->key, 'code' => $code], 'result' => 'failure']);
        };
        if (!is_array($body)) {
            $fail('integration.mapping_failed', ['reason' => 'payload_unavailable']);

            return;
        }
        $params = [];
        foreach ((array) $mapping['params'] as $name => $path) {
            $value = JsonPath::first((string) $path, $body, $found);
            if ($found && $value !== null) {
                $params[$name] = is_scalar($value) ? (is_string($value) ? mb_substr($value, 0, 500) : $value) : mb_substr((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500);
            }
        }
        foreach ((array) $mapping['required'] as $name) {
            if (!array_key_exists($name, $params)) {
                $fail('integration.mapping_failed', ['param' => $name]);

                return;
            }
        }
        $ids = ['integrationId' => $integration->id];
        foreach ((array) $mapping['resolve'] as $r) {
            $hit = $this->refs->lookup($integration, (string) ($params[$r['param']] ?? ''), $r['resourceType']);
            if (!$hit['found']) {
                continue;
            }
            $ids[self::ID_KEYS[$r['resourceType']]] = (string) $hit['resourceId'];
            foreach (['customerId', 'subscriptionId', 'projectId'] as $parent) {
                isset($hit[$parent]) && !isset($ids[$parent]) && $ids[$parent] = (string) $hit[$parent];
            }
        }
        $eventKey = 'integration.'.$integration->key.'.'.$route->key;
        $this->events->publish($eventKey, $params + ['deliveryId' => $delivery->id], $ids, 'integration_delivery:'.$delivery->id, (string) $mapping['severity']);
        $delivery->status = 'processed';
        $delivery->eventKey = $eventKey;
        $delivery->durationMs = ($delivery->durationMs ?? 0) + (int) round((hrtime(true) - $started) / 1_000_000);
        $this->em->flush();
    }
}
