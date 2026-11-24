<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Platform areas that come later: billing connector (Stripe), self-service signup, public branding.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is enforced first by `CapabilityListener`; public operations answer without sign-in.
 */
final class PlatformNotAvailableController
{
    #[Op('GET', '/branding', 'getPublicBranding', 'public')]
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
