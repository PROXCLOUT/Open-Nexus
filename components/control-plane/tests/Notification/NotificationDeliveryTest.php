<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\Entity\Event;
use App\Entity\Webhook;
use App\Event\EventPublished;
use App\Event\Events;
use App\Event\Recipients;
use App\Notification\Delivery\DeliverWebhook;
use App\Notification\Delivery\DeliverWebhookHandler;
use App\Notification\Delivery\NotificationMail;
use App\Notification\Delivery\SendNotificationMail;
use App\Notification\Delivery\SendNotificationMailHandler;
use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use App\Notification\Dispatcher;
use App\Security\Role;
use App\Tests\ApiTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope as MailEnvelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class NotificationDeliveryTest extends ApiTestCase
{
    private const PUBLIC_IP = '93.184.216.34';

    /** Events publisher whose delivery runs on a fixed clock */
    private function events(string $now = '2026-11-23 12:00:00 UTC'): Events
    {
        $c = static::getContainer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(EventPublished::class, new Dispatcher($this->em, $c->get(MessageBusInterface::class), new MockClock($now), new NullLogger(), $c->get(Recipients::class)));

        return new Events($this->em, $dispatcher);
    }

    /** @return list<Envelope> */
    private function sent(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.delivery');

        return $transport->getSent();
    }

    /** @return list<Email> */
    private function deliverMails(): array
    {
        $mailer = new class implements MailerInterface {
            /** @var list<Email> */
            public array $mails = [];

            public function send(RawMessage $message, ?MailEnvelope $envelope = null): void
            {
                $this->mails[] = $message;
            }
        };
        $handler = new SendNotificationMailHandler($this->em, $mailer, new NotificationMail(static::getContainer()->get('translator'), 'nexus@example.test', 'https://panel.example.test'));
        foreach ($this->sent() as $envelope) {
            if ($envelope->getMessage() instanceof SendNotificationMail) {
                $handler($envelope->getMessage());
                $handler($envelope->getMessage()); // redelivery must not send twice
            }
        }

        return $mailer->mails;
    }

    private function webhookHandler(\Closure $respond): DeliverWebhookHandler
    {
        return new DeliverWebhookHandler($this->em, new MockHttpClient($respond), new UrlGuard(false, static fn () => [self::PUBLIC_IP]));
    }

    public function testMailIsRenderedInTheRecipientsLocale(): void
    {
        $this->user('de@example.test', operator: true, locale: 'de');
        $this->user('en@example.test', operator: true, locale: 'en');

        $this->events()->publish('update.security_available', ['version' => '0.2.0', 'channel' => 'stable']);
        $mails = $this->deliverMails();

        self::assertCount(2, $mails);
        $by = [];
        foreach ($mails as $mail) {
            $by[$mail->getTo()[0]->getAddress()] = $mail;
        }
        self::assertSame('Sicherheitsupdate 0.2.0 ist verfügbar', $by['de@example.test']->getSubject());
        self::assertStringContainsString('Guten Tag', $by['de@example.test']->getTextBody());
        self::assertSame('Security update 0.2.0 is available', $by['en@example.test']->getSubject());
        self::assertStringContainsString('Hello', $by['en@example.test']->getTextBody());
        self::assertStringContainsString('https://panel.example.test/system/updates', $by['en@example.test']->getHtmlBody());
        self::assertStringNotContainsString('{version}', $by['en@example.test']->getTextBody());
    }

    public function testEmailPreferencesAreRespected(): void
    {
        $user = $this->user('op@example.test', operator: true);
        $this->api('PUT', '/me/notification-settings', $user, ['email' => ['enabled' => true, 'minSeverity' => 'critical'], 'quietHours' => null]);

        $this->events()->publish('update.available', ['version' => '0.3.0', 'channel' => 'stable']);
        self::assertSame([], $this->sent()); // below the minimum severity

        $this->api('PUT', '/me/notification-settings', $user, ['email' => ['enabled' => false, 'minSeverity' => 'info'], 'quietHours' => null]);
        $this->events()->publish('update.failed', ['version' => '0.3.0', 'code' => 'x']);
        self::assertSame([], $this->sent()); // e-mail off
    }

    public function testQuietHoursDeferNonCriticalButNotCritical(): void
    {
        $user = $this->user('op@example.test', operator: true);
        $this->api('PUT', '/me/notification-settings', $user, ['email' => ['enabled' => true, 'minSeverity' => 'info'], 'quietHours' => ['start' => '22:00', 'end' => '07:00', 'timezone' => 'Europe/Berlin']]);
        self::assertSame('22:00', $this->api('GET', '/me/notification-settings', $user)['quietHours']['start']);

        $night = '2026-11-23 21:30:00 UTC'; // 22:30 in Berlin, 8.5 hours until 07:00
        $this->events($night)->publish('cell.drift', ['name' => 'a', 'desired' => 'present', 'actual' => 'x']);
        $this->events($night)->publish('update.failed', ['version' => '1', 'code' => 'x']);
        $this->events('2026-11-23 11:00:00 UTC')->publish('cell.drift', ['name' => 'b', 'desired' => 'present', 'actual' => 'x']);

        [$warning, $critical, $daytime] = $this->sent();
        self::assertSame(8.5 * 3600 * 1000, (float) $warning->last(DelayStamp::class)->getDelay());
        self::assertNull($critical->last(DelayStamp::class));
        self::assertNull($daytime->last(DelayStamp::class));
    }

    public function testWebhookIsSignedAndRecorded(): void
    {
        $owner = $this->user('owner@example.test');
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        $created = $this->api('POST', "/subscriptions/{$subscription->getId()}/webhooks", $owner, ['url' => 'https://'.self::PUBLIC_IP.'/hook', 'events' => ['maintenance.*', 'subscription.*']]);
        self::assertSame(201, $this->statusCode());
        self::assertStringStartsWith('whsec_', $created['secret']);
        self::assertArrayNotHasKey('secret', $this->items("/subscriptions/{$subscription->getId()}/webhooks", $owner)[0]);

        $ids = ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId()];
        $this->events()->publish('maintenance.scheduled', ['start' => '2026-11-24T03:00:00Z'], $ids);
        $this->events()->publish('subscription.created', ['subscription' => 'Demo'], $ids); // no audience: still delivered to webhooks
        $this->events()->publish('update.applied', ['version' => '1'], $ids + ['x' => 'y']); // operator-only: subscription hooks must not see it
        $messages = array_values(array_filter(array_map(static fn (Envelope $e) => $e->getMessage(), $this->sent()), static fn ($m) => $m instanceof DeliverWebhook));
        self::assertCount(2, $messages);

        $calls = [];
        $handler = $this->webhookHandler(function (string $method, string $url, array $options) use (&$calls) {
            $calls[] = [$method, $url, $options];

            return new MockResponse('ok', ['http_code' => 204]);
        });
        $handler($messages[0]);
        $handler($messages[0]); // idempotent: delivered once

        self::assertCount(1, $calls);
        [$method, $url, $options] = $calls[0];
        self::assertSame('POST', $method);
        self::assertSame('https://'.self::PUBLIC_IP.'/hook', $url);
        self::assertSame(5, (int) $options['timeout']);
        $headers = implode("\n", $options['headers']);
        self::assertStringContainsString('X-Nexus-Signature: sha256='.hash_hmac('sha256', $options['body'], $created['secret']), $headers);
        $event = json_decode($options['body'], true);
        self::assertSame('1.0', $event['specversion']);
        self::assertSame('org.opennexus.maintenance.scheduled', $event['type']);
        self::assertSame(['key' => 'maintenance.scheduled', 'params' => ['start' => '2026-11-24T03:00:00Z'], 'severity' => 'info', 'ids' => $ids], $event['data']);

        $last = $this->items("/subscriptions/{$subscription->getId()}/webhooks", $owner)[0]['lastDelivery'];
        self::assertTrue($last['ok']);
        self::assertSame(204, $last['httpStatus']);
    }

    public function testFailedDeliveriesAreRecordedAndRetried(): void
    {
        $webhook = new Webhook(null, 'https://'.self::PUBLIC_IP.'/hook', 'whsec_x', ['*']);
        $this->em->persist($webhook);
        $this->em->flush();
        $event = $this->events()->publish('update.failed', ['version' => '1', 'code' => 'x']);
        $message = new DeliverWebhook($event->getId(), $webhook->getId());

        $status = 500;
        $handler = $this->webhookHandler(static function () use (&$status) {
            return new MockResponse('', ['http_code' => $status]);
        });
        foreach ([1, 2] as $attempt) {
            try {
                $handler($message);
                self::fail('A failing target must throw so that Messenger retries');
            } catch (\RuntimeException) {
            }
            $this->em->refresh($webhook);
            $last = $webhook->toArray()['lastDelivery'];
            self::assertFalse($last['ok']);
            self::assertSame('http_500', $last['error']);
            self::assertSame($attempt, $last['consecutiveFailures']);
        }

        $status = 200;
        $handler($message);
        $this->em->refresh($webhook);
        self::assertTrue($webhook->toArray()['lastDelivery']['ok']);
        self::assertSame(0, $webhook->toArray()['lastDelivery']['consecutiveFailures']);
    }

    public function testUrlGuardRejectsUnsafeTargets(): void
    {
        $guard = new UrlGuard(false, static fn (string $host) => $host === 'internal.example' ? ['10.0.0.5'] : [self::PUBLIC_IP]);
        foreach (['http://example.com/h', 'https://127.0.0.1/h', 'https://10.1.2.3/h', 'https://192.168.1.1/h', 'https://172.16.0.1/h', 'https://169.254.169.254/latest', 'https://100.64.0.1/h', 'https://[::1]/h', 'https://[::ffff:127.0.0.1]/h', 'https://internal.example/h', 'https://user:pw@example.com/h', 'ftp://example.com/h'] as $url) {
            try {
                $guard->check($url);
                self::fail("{$url} must be rejected");
            } catch (UnsafeWebhookUrl) {
                self::assertTrue(true);
            }
        }
        self::assertSame(['example.com', [self::PUBLIC_IP]], [$guard->check('https://example.com/h')['host'], $guard->check('https://example.com/h')['ips']]);
        self::assertNotEmpty((new UrlGuard(true, static fn () => ['127.0.0.1']))->check('http://localhost/h'), 'dev override allows http and private targets');
    }

    public function testApiRejectsUnsafeWebhookUrls(): void
    {
        $owner = $this->user('owner@example.test');
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        foreach (['http://'.self::PUBLIC_IP.'/h', 'https://127.0.0.1/h', 'https://10.0.0.1/h'] as $url) {
            $this->api('POST', "/subscriptions/{$subscription->getId()}/webhooks", $owner, ['url' => $url, 'events' => ['update.*']]);
            $this->assertProblem(422, 'webhook.url_forbidden', $url);
        }
        $this->api('POST', "/subscriptions/{$subscription->getId()}/webhooks", $owner, ['url' => 'https://'.self::PUBLIC_IP.'/h', 'events' => ['Bad Event']]);
        self::assertSame(422, $this->statusCode());
    }

    public function testDeliveryRechecksTheTargetAndDoesNotRetryForbiddenOnes(): void
    {
        $webhook = new Webhook(null, 'https://10.0.0.9/hook', 'whsec_x', ['*']);
        $this->em->persist($webhook);
        $this->em->flush();
        $event = $this->events()->publish('update.failed', ['version' => '1', 'code' => 'x']);
        $called = false;
        $handler = $this->webhookHandler(static function () use (&$called) {
            $called = true;

            return new MockResponse('');
        });

        $this->expectException(UnrecoverableMessageHandlingException::class);
        try {
            $handler(new DeliverWebhook($event->getId(), $webhook->getId()));
        } finally {
            self::assertFalse($called);
            $this->em->refresh($webhook);
            self::assertSame('url_forbidden', $webhook->toArray()['lastDelivery']['error']);
        }
    }

    public function testWebhookManagementIsRestrictedAndSecretShownOnce(): void
    {
        $owner = $this->user('owner@example.test');
        $dev = $this->user('dev@example.test');
        $readonly = $this->user('ro@example.test');
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        $this->member($dev, $subscription, Role::Developer);
        $this->member($readonly, $subscription, Role::Readonly);
        $operator = $this->user('op@example.test', operator: true);
        $body = ['url' => 'https://'.self::PUBLIC_IP.'/h', 'events' => ['*']];

        $this->api('POST', "/subscriptions/{$subscription->getId()}/webhooks", $readonly, $body);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', "/subscriptions/{$subscription->getId()}/webhooks", $dev, $body);
        self::assertSame(201, $this->statusCode());

        $this->api('POST', '/system/webhooks', $owner, $body);
        self::assertSame(403, $this->statusCode());
        $system = $this->api('POST', '/system/webhooks', $operator, ['events' => ['update.*']] + $body);
        self::assertSame(201, $this->statusCode());
        self::assertNull($system['subscriptionId']);
        self::assertCount(2, $this->api('GET', '/me/notification-settings', $operator)['webhooks']);
        self::assertCount(1, $this->api('GET', '/me/notification-settings', $owner)['webhooks']);

        // A subscription admin cannot delete a platform webhook through the subscription route
        $this->api('DELETE', "/subscriptions/{$subscription->getId()}/webhooks/{$system['id']}", $owner);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', '/system/webhooks/'.$system['id'], $operator);
        self::assertSame(204, $this->statusCode());
    }

    public function testNotificationsReachOnlyTheirAudience(): void
    {
        $owner = $this->user('owner@example.test');
        $editor = $this->user('editor@example.test');
        $readonly = $this->user('ro@example.test');
        $other = $this->user('other@example.test');
        $operator = $this->user('op@example.test', operator: true);
        $subscription = $this->subscription($this->customer('Demo', $owner), 'demo');
        $this->subscription($this->customer('Other', $other), 'other');
        $this->member($editor, $subscription, Role::Editor);
        $this->member($readonly, $subscription, Role::Readonly);
        $ids = ['customerId' => $subscription->customerId(), 'subscriptionId' => $subscription->getId(), 'serviceId' => 'x'];
        $events = $this->events();
        $events->publish('service.deployed', ['service' => 's', 'subscription' => 'Demo', 'revision' => 'r'], $ids);          // developer
        $events->publish('domain.verified', ['hostname' => 'a.example'], $ids + ['domainId' => 'd']);                       // customer
        $events->publish('update.available', ['version' => '1', 'channel' => 'stable']);                                     // operator
        $events->publish('subscription.created', ['subscription' => 'Demo'], $ids);                                          // event only

        $keys = static fn (array $n) => array_column($n, 'key');
        self::assertSame(['domain.verified'], $keys($this->items('/notifications', $owner)));
        self::assertSame(['service.deployed'], $keys($this->items('/notifications', $editor)));
        self::assertSame([], $this->items('/notifications', $readonly));
        self::assertSame([], $this->items('/notifications', $other));
        self::assertSame(['update.available'], $keys($this->items('/notifications', $operator)));
        $this->api('POST', '/notifications/'.$this->items('/notifications', $owner)[0]['id'].'/read', $other);
        self::assertSame(404, $this->statusCode());
        self::assertCount(4, $this->em->getRepository(Event::class)->findAll());
    }

    public function testSettingsValidation(): void
    {
        $user = $this->user('u@example.test');
        $defaults = $this->api('GET', '/me/notification-settings', $user);
        self::assertTrue($defaults['email']['enabled']);
        self::assertNull($defaults['quietHours']);

        foreach ([
            ['email' => ['enabled' => 'yes', 'minSeverity' => 'info'], 'quietHours' => null],
            ['email' => ['enabled' => true, 'minSeverity' => 'loud'], 'quietHours' => null],
            ['email' => ['enabled' => true, 'minSeverity' => 'info'], 'quietHours' => ['start' => '25:00', 'end' => '07:00', 'timezone' => 'UTC']],
            ['email' => ['enabled' => true, 'minSeverity' => 'info'], 'quietHours' => ['start' => '22:00', 'end' => '07:00', 'timezone' => 'Mars/Base']],
        ] as $bad) {
            $this->api('PUT', '/me/notification-settings', $user, $bad);
            self::assertSame(422, $this->statusCode());
        }
    }
}
