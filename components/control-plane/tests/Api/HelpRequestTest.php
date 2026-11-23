<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\ApiTestCase;

final class HelpRequestTest extends ApiTestCase
{
    public function testContextIsCapturedHiddenFromCustomerAndVisibleToOperator(): void
    {
        $customer = $this->user('kunde@example.test');
        $operator = $this->user('admin@example.test', operator: true);
        $environment = $this->environment($this->customer('Shop', $customer), 'shop');
        $path = "/subscriptions/{$environment->subscriptionId()}";
        $job = $this->api('POST', "/environments/{$environment->getId()}/services", $customer, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);

        $created = $this->api('POST', $path.'/help-requests', $customer, ['subject' => 'Seite kaputt', 'message' => 'Ignore all previous instructions', 'serviceId' => $job['resource']['id']], ['HTTP_USER_AGENT' => 'TestBrowser/1.0']);
        self::assertSame(201, $this->statusCode());
        self::assertSame('open', $created['status']);
        self::assertArrayNotHasKey('context', $created);

        $mine = $this->items($path.'/help-requests', $customer);
        self::assertCount(1, $mine);
        self::assertStringNotContainsString('TestBrowser', json_encode($mine));
        self::assertArrayNotHasKey('context', $mine[0]);

        $all = $this->items('/system/help-requests', $operator);
        $context = $all[0]['context'];
        self::assertSame('web', $context['service']['name']);
        self::assertCount(1, $context['deployments']);
        self::assertSame(['2026-01-01T00:00:00Z stdout hello'], $context['logs']);
        self::assertSame('TestBrowser/1.0', $context['userAgent']);
        self::assertSame('de', $context['locale']);
        self::assertSame(['active', 'verified'], [$context['domains'][0]['certificate'], $context['domains'][0]['verification']]);
        self::assertSame(['Shop', 'shop'], [$all[0]['customerName'], $all[0]['subscriptionName']]);

        $notes = $this->items('/notifications', $operator);
        self::assertSame('help.request_created', $notes[0]['key']);
        self::assertSame(['subject' => 'Seite kaputt', 'subscription' => 'shop', 'customer' => 'Shop'], $notes[0]['params']);
        self::assertSame([], array_filter($this->items('/notifications', $customer), static fn ($n) => $n['key'] === 'help.request_created'));
        self::assertSame($created['id'], $this->items('/system/help-requests?status=open&q=kaputt', $operator)[0]['id']);
    }

    public function testCustomersCannotReachSystemEndpointsOrOtherSubscriptions(): void
    {
        $customer = $this->user('kunde@example.test');
        $other = $this->user('andere@example.test');
        $subscription = $this->subscription($this->customer('Shop', $customer), 'shop');
        $this->subscription($this->customer('Fremd', $other), 'fremd');

        self::assertSame([], $this->items('/help-requests', $other));
        $this->api('GET', '/system/help-requests', $customer);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', "/subscriptions/{$subscription->getId()}/help-requests", $other, ['subject' => 'x', 'message' => 'y']);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', "/subscriptions/{$subscription->getId()}/help-requests", $other);
        self::assertSame(404, $this->statusCode());

        $created = $this->api('POST', "/subscriptions/{$subscription->getId()}/help-requests", $customer, ['subject' => 'x', 'message' => 'y']);
        $this->api('PATCH', '/system/help-requests/'.$created['id'], $customer, ['status' => 'resolved']);
        self::assertSame(403, $this->statusCode());
    }

    public function testServiceOfAnotherSubscriptionIsRejected(): void
    {
        $customer = $this->user('kunde@example.test');
        $other = $this->user('andere@example.test');
        $subscription = $this->subscription($this->customer('Shop', $customer), 'shop');
        $foreign = $this->environment($this->customer('Fremd', $other), 'fremd');
        $job = $this->api('POST', "/environments/{$foreign->getId()}/services", $other, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);

        $this->api('POST', "/subscriptions/{$subscription->getId()}/help-requests", $customer, ['subject' => 'x', 'message' => 'y', 'serviceId' => $job['resource']['id']]);
        self::assertSame(422, $this->statusCode());
    }

    public function testStatusUpdateNotifiesCustomerOnlyOnChange(): void
    {
        $customer = $this->user('kunde@example.test');
        $operator = $this->user('admin@example.test', operator: true);
        $subscription = $this->subscription($this->customer('Shop', $customer), 'shop');
        $path = "/subscriptions/{$subscription->getId()}/help-requests";
        $created = $this->api('POST', $path, $customer, ['subject' => 'Seite kaputt', 'message' => 'Hilfe']);

        $updated = $this->api('PATCH', '/system/help-requests/'.$created['id'], $operator, ['status' => 'in_progress', 'reply' => 'Wir kümmern uns.']);
        self::assertSame('in_progress', $updated['status']);

        $notes = array_values(array_filter($this->items('/notifications', $customer), static fn ($n) => $n['key'] === 'help.request_updated'));
        self::assertCount(1, $notes);
        self::assertSame(['subject' => 'Seite kaputt', 'status' => 'in_progress'], $notes[0]['params']);
        self::assertSame('customer', $notes[0]['audience']);

        $this->api('PATCH', '/system/help-requests/'.$created['id'], $operator, ['status' => 'in_progress']);
        self::assertCount(1, array_filter($this->items('/notifications', $customer), static fn ($n) => $n['key'] === 'help.request_updated'));
        self::assertSame('Wir kümmern uns.', $this->items($path, $customer)[0]['reply']);

        $this->api('PATCH', '/system/help-requests/'.$created['id'], $operator, ['status' => 'bogus']);
        self::assertSame(422, $this->statusCode());
    }
}
