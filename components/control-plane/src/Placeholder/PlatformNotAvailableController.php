<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Platform areas that come later: global settings, software update centre, bulk operations, billing connector (Stripe), self-service signup, public branding, update policies.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is enforced first by `CapabilityListener`; public operations answer without sign-in.
 */
final class PlatformNotAvailableController
{
    #[Op('GET', '/branding', 'getPublicBranding', 'public')]
    #[Op('GET', '/system/settings', 'getSystemSettings', 'settings.read')]
    #[Op('GET', '/system/settings/schema', 'getSystemSettingsSchema', 'settings.read')]
    #[Op('POST', '/system/settings/mail/test', 'testSystemMail', 'settings.manage')]
    #[Op('GET', '/system/settings/{section}', 'getSystemSettingsSection', 'settings.read')]
    #[Op('PATCH', '/system/settings/{section}', 'updateSystemSettingsSection', 'settings.manage')]
    #[Op('GET', '/system/software', 'listSoftwareInventory', 'system.read')]
    #[Op('POST', '/system/software/check', 'checkSoftwareUpdates', 'system.update')]
    #[Op('GET', '/software/updates', 'listSoftwareUpdates', 'software.read')]
    #[Op('POST', '/software/updates/apply', 'applySoftwareUpdates', 'software.update')]
    #[Op('GET', '/subscriptions/{subscriptionId}/update-policy', 'getSubscriptionUpdatePolicy', 'software.read')]
    #[Op('PUT', '/subscriptions/{subscriptionId}/update-policy', 'setSubscriptionUpdatePolicy', 'software.policy.manage')]
    #[Op('GET', '/projects/{projectId}/update-policy', 'getProjectUpdatePolicy', 'software.read')]
    #[Op('PUT', '/projects/{projectId}/update-policy', 'setProjectUpdatePolicy', 'software.policy.manage')]
    #[Op('POST', '/bulk/subscriptions', 'bulkSubscriptions', 'authenticated')]
    #[Op('POST', '/bulk/services', 'bulkServices', 'authenticated')]
    #[Op('POST', '/bulk/domains', 'bulkDomains', 'authenticated')]
    #[Op('POST', '/bulk/customers', 'bulkCustomers', 'authenticated')]
    #[Op('GET', '/bulk/operations', 'listBulkOperations', 'authenticated')]
    #[Op('GET', '/bulk/operations/{bulkId}', 'getBulkOperation', 'authenticated')]
    #[Op('POST', '/bulk/operations/{bulkId}/retry-failed', 'retryBulkOperation', 'authenticated')]
    #[Op('POST', '/bulk/operations/{bulkId}/cancel', 'cancelBulkOperation', 'authenticated')]
    #[Op('GET', '/system/billing', 'getSystemBilling', 'billing.read')]
    #[Op('PUT', '/system/billing', 'setSystemBilling', 'billing.manage')]
    #[Op('POST', '/system/billing/test-connection', 'testBillingConnection', 'billing.manage')]
    #[Op('GET', '/system/billing/prices', 'listBillingPrices', 'billing.read')]
    #[Op('PUT', '/system/billing/prices/{planId}', 'setBillingPriceMapping', 'billing.manage')]
    #[Op('POST', '/system/billing/prices/sync', 'syncBillingPrices', 'billing.manage')]
    #[Op('POST', '/system/billing/reconcile', 'reconcileBilling', 'billing.manage')]
    #[Op('GET', '/system/billing/webhook-events', 'listBillingWebhookEvents', 'billing.read')]
    #[Op('GET', '/billing/overview', 'getBillingOverview', 'billing.read')]
    #[Op('GET', '/customers/{customerId}/billing', 'getCustomerBilling', 'billing.read')]
    #[Op('POST', '/customers/{customerId}/billing/refresh', 'refreshCustomerBilling', 'billing.read')]
    #[Op('POST', '/customers/{customerId}/billing/checkout', 'createCheckoutSession', 'billing.checkout')]
    #[Op('POST', '/customers/{customerId}/billing/portal', 'createBillingPortalSession', 'billing.checkout')]
    #[Op('GET', '/customers/{customerId}/invoices', 'listCustomerInvoices', 'billing.read')]
    #[Op('POST', '/billing/webhooks/stripe', 'receiveStripeWebhook', 'public')]
    #[Op('GET', '/signup/plans', 'listSignupPlans', 'public')]
    #[Op('POST', '/signup', 'startSignup', 'public')]
    #[Op('POST', '/signup/verify', 'verifySignup', 'public')]
    #[Op('GET', '/signup/{signupToken}', 'getSignupStatus', 'public')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
