<?php

declare(strict_types=1);

namespace App\Integration\Subscription;

use App\Audit\Audit;
use App\Entity\Event;
use App\Entity\Integration;
use App\Entity\IntegrationSubscription;
use App\Entity\Wire;
use App\Integration\ActionRunner;
use App\Integration\Integrations;
use App\Integration\Net\Outbound;
use App\Integration\Net\OutboundFailure;
use App\Integration\Render;
use App\Notification\Delivery\DeliverWebhookHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends one event to the external system: through an action of the integration (`transform` gives its input) or as a POST to a path (`transform` is the
 * JSON body, empty = CloudEvents as with webhooks). Only `params` and `ids` of the event are sent, never customer content. A failure throws, so Messenger repeats
 * the delivery with back-off (the `delivery` transport); the outcome of the last attempt is kept on the subscription.
 */
#[AsMessageHandler]
final readonly class DeliverSubscriptionHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private Integrations $integrations,
        private ActionRunner $runner,
        private Outbound $outbound,
        private Audit $audit,
        private \App\Module\Modules $modules,
    ) {
    }

    public function __invoke(DeliverSubscription $message): void
    {
        if (!$this->modules->enabled(\App\Module\Modules::INTEGRATIONS)) {
            return; // HP-10: a switched-off module sends nothing
        }
        $sub = $this->em->find(IntegrationSubscription::class, $message->subscriptionId);
        $event = $this->em->find(Event::class, $message->eventId);
        $integration = $sub === null ? null : $this->em->find(Integration::class, $sub->integrationId);
        if ($sub === null || $event === null || $integration === null || !$sub->enabled || !$integration->enabled) {
            return;
        }
        $context = ['event' => ['key' => $event->getKey(), 'severity' => $event->getSeverity(), 'time' => Wire::iso($event->getCreatedAt()), 'params' => $event->getParams(), 'ids' => $event->getIds()]];
        $def = $sub->def;
        $transform = $def['transform'] ?? null;
        $status = null;
        try {
            if (isset($def['target']['actionKey'])) {
                $action = $this->integrations->action($integration, (string) $def['target']['actionKey']);
                $r = $this->runner->run($integration, $action, (array) (Render::value($transform ?? [], $context) ?? []), ['run' => $event->getId(), 'step' => $sub->id], false, 'extension:int_'.$integration->key);
                $status = $r['status'];
            } else {
                $headers = $transform === null ? ['Content-Type' => 'application/cloudevents+json'] : [];
                $body = $transform === null ? DeliverWebhookHandler::body($event) : Render::value($transform, $context);
                $r = $this->outbound->send($integration, 'POST', (string) $def['target']['rawPath'], [], $headers, $body, 'json');
                $status = $r['status'];
                $status >= 200 && $status < 300 || throw new OutboundFailure('integration.action_failed', ['httpStatus' => $status], $status >= 500 || $status === 429);
                $this->integrations->outcome($integration, true);
            }
        } catch (OutboundFailure $f) {
            $this->record($sub, false, $status ?? ($f->params['httpStatus'] ?? null), $f->errorCode);
            $this->audit->log('integration.subscription.delivered', ['actor' => 'extension:int_'.$integration->key, 'category' => 'extension', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['subscription_id' => $sub->id, 'http_status' => $f->params['httpStatus'] ?? null], 'result' => 'failure']);
            if ($f->retryable) {
                throw new \RuntimeException($f->errorCode, 0, $f); // Messenger tries again later
            }

            return;
        }
        $this->record($sub, true, $status, null);
        $this->audit->log('integration.subscription.delivered', ['actor' => 'extension:int_'.$integration->key, 'category' => 'extension', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['subscription_id' => $sub->id, 'http_status' => $status]]);
    }

    private function record(IntegrationSubscription $sub, bool $ok, ?int $status, ?string $error): void
    {
        $failures = $ok ? 0 : (int) ($sub->lastDelivery['consecutiveFailures'] ?? 0) + 1;
        $sub->lastDelivery = ['at' => Wire::iso(new \DateTimeImmutable()), 'ok' => $ok, 'httpStatus' => $status, 'error' => $error, 'consecutiveFailures' => $failures];
        $this->em->flush();
    }
}
