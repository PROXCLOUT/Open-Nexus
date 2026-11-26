<?php

declare(strict_types=1);

namespace App\Tests\Api;

/** Integrations are operator business (`integration.read` / `integration.manage`): customers get 403, a read-only operator and a Techniker read but never change, an administrator manages actions, routes, subscriptions and cards. */
final class IntegrationAuthzTest extends AiTestCase
{
    /** @return array<string, mixed> */
    private function integration(): array
    {
        $i = $this->api('POST', '/system/integrations', $this->operator, ['key' => 'portal', 'name' => 'Portal', 'baseUrl' => 'https://plane.example.org', 'healthPath' => '/api/v1/users/me/', 'auth' => ['type' => 'none']]);
        self::assertSame(201, $this->statusCode(), json_encode($i));

        return $i;
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> every operation of this test on `$base` */
    private function calls(string $base): array
    {
        return [
            ['GET', $base.'/actions', []], ['GET', $base.'/actions/get_issue', []], ['DELETE', $base.'/actions/get_issue', []],
            ['DELETE', $base.'/routes/ping', []],
            ['GET', $base.'/subscriptions', []], ['PUT', $base.'/subscriptions/x', ['name' => 'x']], ['DELETE', $base.'/subscriptions/x', []],
            ['GET', $base.'/cards', []], ['GET', $base.'/cards/invoices', []], ['PUT', $base.'/cards/invoices', ['title' => ['de' => 'x']]], ['DELETE', $base.'/cards/invoices', []],
        ];
    }

    public function testCustomersAndStrangersGet403OnEveryOperation(): void
    {
        $i = $this->integration();
        $owner = $this->user('owner@example.test');
        $this->customer('Alpha', $owner);
        foreach ($this->calls('/system/integrations/'.$i['id']) as [$method, $path, $body]) {
            $this->api($method, $path, $owner, $body);
            self::assertSame(403, $this->statusCode(), $method.' '.$path);
        }
    }

    public function testReadOnlyOperatorAndTechnicianMayReadButNotChange(): void
    {
        $i = $this->integration();
        $base = '/system/integrations/'.$i['id'];
        $this->api('POST', $base.'/actions', $this->operator, ['key' => 'get_issue', 'name' => 'Issue', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/api/v1/issues/{{input.issue}}', 'responseMapping' => ['title' => '$.name']]);
        self::assertSame(201, $this->statusCode());
        $reader = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        foreach ([$reader, $tech] as $who) {
            self::assertSame(1, $this->api('GET', $base.'/actions', $who)['total'] ?? count($this->api('GET', $base.'/actions', $who)['items']));
            $this->api('GET', $base.'/actions/get_issue', $who);
            self::assertSame(200, $this->statusCode());
            foreach ([['DELETE', $base.'/actions/get_issue', []], ['DELETE', $base.'/routes/ping', []], ['DELETE', $base.'/subscriptions/x', []], ['PUT', $base.'/subscriptions/x', ['name' => 'x']], ['PUT', $base.'/cards/invoices', ['title' => ['de' => 'x']]], ['DELETE', $base.'/cards/invoices', []]] as [$method, $path, $body]) {
                $this->api($method, $path, $who, $body);
                self::assertSame(403, $this->statusCode(), $who->getEmail().' '.$method.' '.$path);
            }
        }
        $this->api('GET', $base.'/actions/get_issue', $this->operator);
        self::assertSame(200, $this->statusCode(), 'the action survived');
    }

    public function testAdministratorManagesActionsRoutesSubscriptionsAndCards(): void
    {
        $i = $this->integration();
        $base = '/system/integrations/'.$i['id'];
        $this->api('PUT', $base.'/secrets/shared', $this->operator, ['generate' => true]);
        $this->api('POST', $base.'/actions', $this->operator, ['key' => 'list_invoices', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/api/customers/{{input.customer}}/invoices', 'responseMapping' => ['items' => '$.items']]);
        $this->api('POST', $base.'/actions', $this->operator, ['key' => 'notify', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/hooks', 'body' => ['text' => '{{input.text}}']]);
        self::assertSame(201, $this->statusCode());

        $this->api('POST', $base.'/routes', $this->operator, ['key' => 'ping', 'verification' => ['type' => 'shared_token', 'secretRef' => 'shared', 'signatureHeader' => 'X-Token'], 'mapping' => ['params' => ['a' => '$.a']]]);
        self::assertSame(201, $this->statusCode());
        $this->api('DELETE', $base.'/routes/ping', $this->operator);
        self::assertContains($this->statusCode(), [200, 204]);

        $sub = $this->api('POST', $base.'/subscriptions', $this->operator, ['name' => 'Fehler', 'eventPattern' => 'service.health_failed', 'target' => ['actionKey' => 'notify'], 'transform' => ['text' => 'Dienst {{event.params.service}}']]);
        self::assertSame(201, $this->statusCode(), json_encode($sub));
        self::assertNotEmpty($this->api('GET', $base.'/subscriptions', $this->operator)['items']);
        $this->api('PUT', $base.'/subscriptions/'.$sub['id'], $this->operator, ['name' => 'Fehler neu', 'eventPattern' => 'service.health_failed', 'target' => ['actionKey' => 'notify'], 'transform' => ['text' => 'x']]);
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', $base.'/subscriptions/'.$sub['id'], $this->operator);
        self::assertContains($this->statusCode(), [200, 204]);

        $card = ['key' => 'invoices', 'title' => ['de' => 'Rechnungen', 'en' => 'Invoices'], 'type' => 'list', 'placement' => 'customer_overview', 'actionKey' => 'list_invoices', 'actionInput' => ['customer' => '{{resource.externalId}}'], 'cacheTtlSeconds' => 0, 'itemsPath' => '$.items', 'fields' => ['title' => '$.number', 'value' => '$.amount', 'status' => '$.state', 'link' => '$.url'], 'statusMap' => ['paid' => 'ok', 'overdue' => 'critical'], 'visibilityCapability' => 'customer.read'];
        $this->api('POST', $base.'/cards', $this->operator, $card);
        self::assertSame(201, $this->statusCode());
        self::assertNotEmpty($this->api('GET', $base.'/cards', $this->operator)['items']);
        self::assertSame('invoices', $this->api('GET', $base.'/cards/invoices', $this->operator)['key']);
        $this->api('PUT', $base.'/cards/invoices', $this->operator, ['title' => ['de' => 'Belege', 'en' => 'Receipts']] + $card);
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', $base.'/cards/invoices', $this->operator);
        self::assertContains($this->statusCode(), [200, 204]);

        $this->api('GET', $base.'/actions/notify', $this->operator);
        self::assertSame(200, $this->statusCode());
        $this->api('DELETE', $base.'/actions/notify', $this->operator);
        self::assertContains($this->statusCode(), [200, 204]);
    }
}
