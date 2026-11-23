<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

use App\Entity\Delivery;
use App\Entity\Notification;
use App\Entity\Webhook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Format and signature: contracts/webhooks.md. A failed attempt throws so that Messenger retries with backoff. */
#[AsMessageHandler]
final readonly class DeliverWebhookHandler
{
    public const TIMEOUT_SECONDS = 5;

    public function __construct(
        private EntityManagerInterface $em,
        private HttpClientInterface $http,
        private UrlGuard $guard,
    ) {
    }

    public function __invoke(DeliverWebhook $message): void
    {
        $webhook = $this->em->find(Webhook::class, $message->webhookId);
        $notification = $this->em->find(Notification::class, $message->notificationId);
        if ($webhook === null || $notification === null || $this->em->getRepository(Delivery::class)->findOneBy(['notificationId' => $notification->getId(), 'channel' => 'webhook', 'recipient' => $webhook->getId()])) {
            return; // webhook deleted, or redelivery of something already delivered
        }

        try {
            $target = $this->guard->check($webhook->getUrl());
        } catch (UnsafeWebhookUrl $e) {
            $this->fail($webhook, null, 'url_forbidden');

            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }

        $body = self::body($notification);
        $options = [
            'timeout' => self::TIMEOUT_SECONDS,
            'max_redirects' => 0,
            'body' => $body,
            'headers' => [
                'Content-Type' => 'application/cloudevents+json',
                'X-Nexus-Signature' => self::signature($body, $webhook->getSecret()),
                'X-Nexus-Delivery' => $notification->getId(),
            ],
        ];
        if (!filter_var($target['host'], FILTER_VALIDATE_IP)) {
            $options['resolve'] = [$target['host'] => $target['ips'][0]]; // connect to the vetted address only
        }

        try {
            $status = $this->http->request('POST', $webhook->getUrl(), $options)->getStatusCode();
        } catch (\Throwable $e) {
            $this->fail($webhook, null, $e instanceof TimeoutExceptionInterface ? 'timeout' : 'transport');

            throw $e;
        }
        if ($status < 200 || $status >= 300) {
            $this->fail($webhook, $status, 'http_'.$status);

            throw new \RuntimeException("Webhook {$webhook->getId()} answered HTTP {$status}");
        }

        $webhook->recordAttempt(true, $status, null);
        $this->em->persist(new Delivery($notification->getId(), 'webhook', $webhook->getId()));
        $this->em->flush();
    }

    /** CloudEvents 1.0, structured JSON */
    public static function body(Notification $notification): string
    {
        return json_encode([
            'specversion' => '1.0',
            'id' => $notification->getId(),
            'source' => 'urn:opennexus:control-plane',
            'type' => 'org.opennexus.'.$notification->getKey(),
            'time' => $notification->getCreatedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'datacontenttype' => 'application/json',
            'data' => [
                'key' => $notification->getKey(),
                'params' => (object) $notification->getParams(),
                'severity' => $notification->getSeverity(),
                'projectId' => $notification->getProjectId(),
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function signature(string $body, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    private function fail(Webhook $webhook, ?int $status, string $error): void
    {
        $webhook->recordAttempt(false, $status, $error);
        $this->em->flush();
    }
}
