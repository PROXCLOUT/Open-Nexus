<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Integrations and service accounts (ADR-0013), metrics, node capacity and capacity preview, impersonation ("view as customer").
 * Routed so that `tests/Contract` proves contract and code agree; they answer 501 `feature.not_available`.
 * Operations with a scope-dependent capability (a string with `|`, e.g. metrics) pass the listener; code will check the capability of the scope later.
 */
final class ReservedNotAvailableController
{
    #[Op('GET', '/impersonations', 'listImpersonations', 'support.impersonate')]
    #[Op('POST', '/impersonations', 'createImpersonation', 'support.impersonate')]
    #[Op('GET', '/impersonations/current', 'getCurrentImpersonation', 'authenticated')]
    #[Op('DELETE', '/impersonations/{impersonationId}', 'endImpersonation', 'authenticated')]
    #[Op('GET', '/system/nodes/{nodeId}/capacity', 'getNodeCapacity', 'system.read')]
    #[Op('POST', '/capacity/preview', 'previewCapacity', 'subscription.limits | project.manage | project.move | subscription.create | project.create (je nach change)')]
    #[Op('GET', '/system/integrations', 'listIntegrations', 'integration.read')]
    #[Op('POST', '/system/integrations', 'createIntegration', 'integration.manage')]
    #[Op('GET', '/system/integrations/templates', 'listIntegrationTemplates', 'integration.read')]
    #[Op('GET', '/system/integrations/{integrationId}', 'getIntegration', 'integration.read')]
    #[Op('PUT', '/system/integrations/{integrationId}', 'updateIntegration', 'integration.manage')]
    #[Op('PATCH', '/system/integrations/{integrationId}', 'setIntegrationEnabled', 'integration.manage')]
    #[Op('DELETE', '/system/integrations/{integrationId}', 'deleteIntegration', 'integration.manage')]
    #[Op('POST', '/system/integrations/{integrationId}/test', 'testIntegration', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/secrets', 'listIntegrationSecrets', 'integration.read')]
    #[Op('PUT', '/system/integrations/{integrationId}/secrets/{secretName}', 'setIntegrationSecret', 'integration.manage')]
    #[Op('DELETE', '/system/integrations/{integrationId}/secrets/{secretName}', 'deleteIntegrationSecret', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/routes', 'listIntegrationRoutes', 'integration.read')]
    #[Op('POST', '/system/integrations/{integrationId}/routes', 'createIntegrationRoute', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/routes/{routeKey}', 'getIntegrationRoute', 'integration.read')]
    #[Op('PUT', '/system/integrations/{integrationId}/routes/{routeKey}', 'updateIntegrationRoute', 'integration.manage')]
    #[Op('DELETE', '/system/integrations/{integrationId}/routes/{routeKey}', 'deleteIntegrationRoute', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/deliveries', 'listIntegrationDeliveries', 'integration.read')]
    #[Op('GET', '/system/integrations/{integrationId}/deliveries/{deliveryId}', 'getIntegrationDelivery', 'integration.read')]
    #[Op('POST', '/system/integrations/{integrationId}/deliveries/{deliveryId}/redeliver', 'redeliverIntegrationDelivery', 'integration.manage')]
    #[Op('POST', '/hooks/i/{integrationKey}/{routeKey}', 'receiveIntegrationHook', 'public')]
    #[Op('GET', '/system/integrations/{integrationId}/actions', 'listIntegrationActions', 'integration.read')]
    #[Op('POST', '/system/integrations/{integrationId}/actions', 'createIntegrationAction', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/actions/{actionKey}', 'getIntegrationAction', 'integration.read')]
    #[Op('PUT', '/system/integrations/{integrationId}/actions/{actionKey}', 'updateIntegrationAction', 'integration.manage')]
    #[Op('DELETE', '/system/integrations/{integrationId}/actions/{actionKey}', 'deleteIntegrationAction', 'integration.manage')]
    #[Op('POST', '/system/integrations/{integrationId}/actions/{actionKey}/test', 'testIntegrationAction', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/subscriptions', 'listIntegrationSubscriptions', 'integration.read')]
    #[Op('POST', '/system/integrations/{integrationId}/subscriptions', 'createIntegrationSubscription', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', 'getIntegrationSubscription', 'integration.read')]
    #[Op('PUT', '/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', 'updateIntegrationSubscription', 'integration.manage')]
    #[Op('DELETE', '/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', 'deleteIntegrationSubscription', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/cards', 'listIntegrationCards', 'integration.read')]
    #[Op('POST', '/system/integrations/{integrationId}/cards', 'createIntegrationCard', 'integration.manage')]
    #[Op('GET', '/system/integrations/{integrationId}/cards/{cardKey}', 'getIntegrationCard', 'integration.read')]
    #[Op('PUT', '/system/integrations/{integrationId}/cards/{cardKey}', 'updateIntegrationCard', 'integration.manage')]
    #[Op('DELETE', '/system/integrations/{integrationId}/cards/{cardKey}', 'deleteIntegrationCard', 'integration.manage')]
    #[Op('GET', '/cards', 'listCards', 'authenticated')]
    #[Op('POST', '/integrations/{integrationId}/sso-link', 'createIntegrationSsoLink', 'authenticated')]
    #[Op('GET', '/integrations/sso/jwks', 'getIntegrationSsoJwks', 'public')]
    #[Op('GET', '/external-refs/resolve', 'resolveExternalRef', 'integration.read')]
    #[Op('PUT', '/external-refs/{resourceType}/{resourceId}/{integrationId}', 'setExternalRef', 'integration.manage')]
    #[Op('DELETE', '/external-refs/{resourceType}/{resourceId}/{integrationId}', 'removeExternalRef', 'integration.manage')]
    #[Op('GET', '/system/service-accounts', 'listServiceAccounts', 'serviceaccount.read')]
    #[Op('POST', '/system/service-accounts', 'createServiceAccount', 'serviceaccount.manage')]
    #[Op('GET', '/system/service-accounts/{serviceAccountId}', 'getServiceAccount', 'serviceaccount.read')]
    #[Op('PUT', '/system/service-accounts/{serviceAccountId}', 'updateServiceAccount', 'serviceaccount.manage')]
    #[Op('DELETE', '/system/service-accounts/{serviceAccountId}', 'deleteServiceAccount', 'serviceaccount.manage')]
    #[Op('GET', '/system/service-accounts/{serviceAccountId}/tokens', 'listServiceAccountTokens', 'serviceaccount.read')]
    #[Op('POST', '/system/service-accounts/{serviceAccountId}/tokens', 'createServiceAccountToken', 'serviceaccount.manage')]
    #[Op('DELETE', '/system/service-accounts/{serviceAccountId}/tokens/{serviceAccountTokenId}', 'revokeServiceAccountToken', 'serviceaccount.manage')]
    #[Op('GET', '/metrics/series', 'getMetricSeries', 'system.read (scope=node) | subscription.read | project.read | service.read')]
    #[Op('GET', '/metrics/summary', 'getMetricSummary', 'system.read (scope=node) | subscription.read | project.read | service.read')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
