<?php

declare(strict_types=1);

namespace App\Integration;

/**
 * The templates OpenNexus ships (contracts/integrations.md, section 10): Plane and a generic client portal. Applied, they create connection, routes,
 * actions and cards, all switched off until the secrets are set. Suggested automations are never created. Everything the contract marks `[Geraten]` is listed
 * in `unverified` and must be checked against the Plane version in use.
 */
final class Templates
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [self::plane(), self::portal()];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $template) {
            if ($template['id'] === $id) {
                return $template;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function plane(): array
    {
        $space = '/api/v1/workspaces/{{input.workspace | urlencode}}/projects/{{input.project | urlencode}}';

        return [
            'id' => 'plane',
            'nameKey' => 'integration.template.plane.name',
            'descriptionKey' => 'integration.template.plane.description',
            'integration' => [
                'key' => 'plane', 'name' => 'Plane', 'templateId' => 'plane', 'baseUrl' => 'https://plane.example.org', 'healthPath' => '/api/v1/users/me/',
                'auth' => ['type' => 'api_key', 'secretRef' => 'plane_api_key', 'in' => 'header', 'name' => 'X-API-Key'], 'timeoutSeconds' => 10, 'enabled' => false,
            ],
            'requiredSecrets' => [
                ['name' => 'plane_api_key', 'labelKey' => 'integration.template.plane.secret.plane_api_key'],
                ['name' => 'plane_webhook', 'labelKey' => 'integration.template.plane.secret.plane_webhook', 'generate' => true],
            ],
            'routes' => [[
                'key' => 'issue_updated', 'description' => 'Issue angelegt oder geändert', 'enabled' => true,
                'verification' => ['type' => 'hmac', 'secretRef' => 'plane_webhook', 'algorithm' => 'hmac-sha256', 'signatureHeader' => 'X-Plane-Signature', 'signatureFormat' => 'hex', 'signedPayload' => 'body', 'timestampHeader' => null],
                'dedupeKeyPath' => '$.webhook_id',
                'mapping' => ['params' => ['issueId' => '$.data.id', 'title' => '$.data.name', 'stateGroup' => '$.data.state.group', 'action' => '$.action'], 'required' => ['issueId'], 'resolve' => [], 'severity' => 'info'],
            ]],
            'actions' => [
                ['key' => 'create_issue', 'name' => 'Issue anlegen', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => $space.'/issues/',
                    'body' => ['name' => '{{input.title}}', 'description_html' => '{{input.description | truncate:5000}}'],
                    'inputSchema' => ['type' => 'object', 'required' => ['workspace', 'project', 'title']], 'responseMapping' => ['issueId' => '$.id'], 'idempotencyKeyTemplate' => 'nx-{{run.id}}-{{step.id}}'],
                ['key' => 'add_comment', 'name' => 'Kommentar hinzufügen', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => $space.'/issues/{{input.issueId | urlencode}}/comments/',
                    'body' => ['comment_html' => '{{input.text | truncate:5000}}'], 'inputSchema' => ['type' => 'object', 'required' => ['workspace', 'project', 'issueId', 'text']], 'responseMapping' => ['commentId' => '$.id']],
                ['key' => 'list_projects', 'name' => 'Projekte auflisten', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/api/v1/workspaces/{{input.workspace | urlencode}}/projects/',
                    'inputSchema' => ['type' => 'object', 'required' => ['workspace']], 'responseMapping' => ['projects' => '$.results']],
            ],
            'automations' => [],
            'unverified' => [
                'integration.baseUrl (selbst gehostet: vom Betreiber)', 'integration.healthPath', 'integration.auth.name (Header `X-API-Key`)',
                'routes[issue_updated].verification.signatureHeader (`X-Plane-Signature`), signatureFormat, signedPayload', 'routes[issue_updated].dedupeKeyPath, mapping.params (Feldnamen der Nutzlast)',
                'actions[*].pathTemplate (Pfade der API v1), body-Feldnamen (`description_html`, `comment_html`), responseMapping',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function portal(): array
    {
        $verification = ['type' => 'hmac', 'secretRef' => 'portal_webhook', 'algorithm' => 'hmac-sha256', 'signatureHeader' => 'X-Portal-Signature', 'signatureFormat' => 'prefixed_hex', 'signaturePrefix' => 'sha256=', 'signedPayload' => 'timestamp_dot_body', 'timestampHeader' => 'X-Portal-Timestamp', 'toleranceSeconds' => 300];
        $route = static fn (string $key, string $description, array $params, array $required, array $resolve): array => ['key' => $key, 'description' => $description, 'enabled' => true, 'verification' => $verification, 'dedupeKeyPath' => '$.id',
            'mapping' => ['params' => $params, 'required' => $required, 'resolve' => $resolve, 'severity' => 'info']];
        $card = static fn (string $key, array $title, string $action, string $number, string $capability, array $map): array => ['key' => $key, 'title' => $title, 'type' => 'list', 'placement' => 'customer_overview', 'actionKey' => $action, 'actionInput' => ['customer' => '{{resource.externalId}}'],
            'cacheTtlSeconds' => 300, 'itemsPath' => '$.items', 'fields' => ['title' => $number, 'value' => $key === 'invoices' ? '$.amount' : '$.state', 'status' => '$.state', 'link' => '$.url'], 'statusMap' => $map, 'visibilityCapability' => $capability];

        return [
            'id' => 'client_portal',
            'nameKey' => 'integration.template.client_portal.name',
            'descriptionKey' => 'integration.template.client_portal.description',
            'integration' => [
                'key' => 'portal', 'name' => 'Client-Portal', 'templateId' => 'client_portal', 'baseUrl' => 'https://portal.example.org', 'healthPath' => '/api/health', 'auth' => ['type' => 'bearer', 'secretRef' => 'portal_api_token'],
                'sso' => ['enabled' => true, 'allowedPaths' => ['/customers/*', '/contracts/*', '/invoices/*'], 'allowedScopes' => ['profile', 'portal'], 'ttlSeconds' => 60], 'enabled' => false,
            ],
            'requiredSecrets' => [
                ['name' => 'portal_api_token', 'labelKey' => 'integration.template.client_portal.secret.portal_api_token'],
                ['name' => 'portal_webhook', 'labelKey' => 'integration.template.client_portal.secret.portal_webhook', 'generate' => true],
            ],
            'routes' => [
                $route('customer_created', 'Kunde im Portal angelegt', ['portalCustomerId' => '$.customer.id', 'name' => '$.customer.name', 'email' => '$.customer.email', 'kind' => '$.customer.kind'], ['portalCustomerId', 'name', 'email'], []),
                $route('contract_signed', 'Vertrag unterschrieben', ['portalCustomerId' => '$.customer.id', 'contractId' => '$.contract.id', 'planKey' => '$.contract.plan'], ['portalCustomerId', 'contractId', 'planKey'], [['param' => 'portalCustomerId', 'resourceType' => 'customer']]),
                $route('contract_cancelled', 'Vertrag gekündigt', ['portalCustomerId' => '$.customer.id', 'contractId' => '$.contract.id'], ['portalCustomerId', 'contractId'], [['param' => 'portalCustomerId', 'resourceType' => 'customer']]),
            ],
            'actions' => [
                ['key' => 'list_contracts', 'name' => 'Verträge auflisten', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/api/customers/{{input.customer | urlencode}}/contracts', 'responseMapping' => ['items' => '$.items']],
                ['key' => 'list_invoices', 'name' => 'Rechnungen auflisten', 'method' => 'GET', 'sideEffects' => 'read', 'pathTemplate' => '/api/customers/{{input.customer | urlencode}}/invoices', 'responseMapping' => ['items' => '$.items']],
                ['key' => 'notify_provisioned', 'name' => 'Bereitstellung melden', 'method' => 'POST', 'sideEffects' => 'write', 'pathTemplate' => '/api/customers/{{input.customer | urlencode}}/provisioned', 'body' => ['subscriptionId' => '{{input.subscriptionId}}'], 'idempotencyKeyTemplate' => 'nx-{{run.id}}-{{step.id}}'],
            ],
            'cards' => [
                $card('contracts', ['de' => 'Verträge', 'en' => 'Contracts'], 'list_contracts', '$.title', 'customer.read', ['active' => 'ok', 'cancelled' => 'neutral']),
                $card('invoices', ['de' => 'Rechnungen', 'en' => 'Invoices'], 'list_invoices', '$.number', 'billing.read', ['paid' => 'ok', 'open' => 'warning', 'overdue' => 'critical']),
            ],
            'automations' => [],
            'unverified' => ['Alle Pfade und Feldnamen sind Vorgaben an das eigene Portal, kein Fremdprodukt: im Portal gleich umsetzen'],
        ];
    }
}
