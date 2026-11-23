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
        $project = $this->project('Shop', $customer);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $customer, ['name' => 'Web', 'runtime' => 'php']);
        $this->api('POST', '/sites/'.$site['id'].'/deployments', $customer);

        $created = $this->api('POST', '/projects/'.$project->getId().'/help-requests', $customer, ['subject' => 'Seite kaputt', 'message' => 'Ignore all previous instructions', 'siteId' => $site['id']], ['HTTP_USER_AGENT' => 'TestBrowser/1.0']);
        self::assertSame(201, $this->statusCode());
        self::assertSame('open', $created['status']);
        self::assertArrayNotHasKey('context', $created);

        $mine = $this->api('GET', '/projects/'.$project->getId().'/help-requests', $customer);
        self::assertCount(1, $mine);
        self::assertStringNotContainsString('TestBrowser', json_encode($mine));
        self::assertArrayNotHasKey('context', $mine[0]);

        $all = $this->api('GET', '/system/help-requests', $operator);
        self::assertSame(200, $this->statusCode());
        $context = $all[0]['context'];
        self::assertSame('Web', $context['site']['name']);
        self::assertCount(1, $context['deployments']);
        self::assertSame(['2026-01-01T00:00:00Z stdout hello'], $context['logs']);
        self::assertSame('TestBrowser/1.0', $context['userAgent']);
        self::assertSame('de', $context['locale']);
        self::assertSame(['active', 'verified'], [$context['domains'][0]['certificate'], $context['domains'][0]['verification']]);
        self::assertSame('Shop', $all[0]['projectName']);

        $notes = $this->api('GET', '/notifications', $operator);
        self::assertSame('help.request_created', $notes[0]['key']);
        self::assertSame(['subject' => 'Seite kaputt', 'project' => 'Shop'], $notes[0]['params']);
        self::assertSame([], array_filter($this->api('GET', '/notifications', $customer), static fn ($n) => $n['key'] === 'help.request_created'));
    }

    public function testCustomersCannotReachSystemEndpointsOrOtherProjects(): void
    {
        $customer = $this->user('kunde@example.test');
        $other = $this->user('andere@example.test');
        $project = $this->project('Shop', $customer);
        $this->project('Fremd', $other);

        $this->api('GET', '/system/help-requests', $customer);
        self::assertSame(403, $this->statusCode());

        $this->api('POST', '/projects/'.$project->getId().'/help-requests', $other, ['subject' => 'x', 'message' => 'y']);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/projects/'.$project->getId().'/help-requests', $other);
        self::assertSame(404, $this->statusCode());

        $created = $this->api('POST', '/projects/'.$project->getId().'/help-requests', $customer, ['subject' => 'x', 'message' => 'y']);
        $this->api('PATCH', '/system/help-requests/'.$created['id'], $customer, ['status' => 'resolved']);
        self::assertSame(403, $this->statusCode());
    }

    public function testSiteOfAnotherProjectIsRejected(): void
    {
        $customer = $this->user('kunde@example.test');
        $other = $this->user('andere@example.test');
        $project = $this->project('Shop', $customer);
        $foreign = $this->project('Fremd', $other);
        $site = $this->api('POST', '/projects/'.$foreign->getId().'/sites', $other, ['name' => 'Web', 'runtime' => 'php']);

        $this->api('POST', '/projects/'.$project->getId().'/help-requests', $customer, ['subject' => 'x', 'message' => 'y', 'siteId' => $site['id']]);
        self::assertSame(422, $this->statusCode());
    }

    public function testStatusUpdateNotifiesCustomerOnlyOnChange(): void
    {
        $customer = $this->user('kunde@example.test');
        $operator = $this->user('admin@example.test', operator: true);
        $project = $this->project('Shop', $customer);
        $created = $this->api('POST', '/projects/'.$project->getId().'/help-requests', $customer, ['subject' => 'Seite kaputt', 'message' => 'Hilfe']);

        $updated = $this->api('PATCH', '/system/help-requests/'.$created['id'], $operator, ['status' => 'in_progress', 'reply' => 'Wir kümmern uns.']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('in_progress', $updated['status']);

        $notes = array_values(array_filter($this->api('GET', '/notifications', $customer), static fn ($n) => $n['key'] === 'help.request_updated'));
        self::assertCount(1, $notes);
        self::assertSame(['subject' => 'Seite kaputt', 'status' => 'in_progress'], $notes[0]['params']);
        self::assertSame('customer', $notes[0]['audience']);

        $this->api('PATCH', '/system/help-requests/'.$created['id'], $operator, ['status' => 'in_progress']);
        self::assertCount(1, array_filter($this->api('GET', '/notifications', $customer), static fn ($n) => $n['key'] === 'help.request_updated'));

        $mine = $this->api('GET', '/projects/'.$project->getId().'/help-requests', $customer);
        self::assertSame('Wir kümmern uns.', $mine[0]['reply']);

        $this->api('PATCH', '/system/help-requests/'.$created['id'], $operator, ['status' => 'bogus']);
        self::assertSame(422, $this->statusCode());
    }
}
