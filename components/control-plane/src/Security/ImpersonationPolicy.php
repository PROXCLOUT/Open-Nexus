<?php

declare(strict_types=1);

namespace App\Security;

/**
 * What is never allowed during "view as customer", not even in `act` mode (contracts/support-access.md "Immer verboten"): the fixed set of `operationId`s.
 * A test compares this set with the contract: every operation about tokens, credentials, sessions, payment, account deletion or membership is either here
 * or lacks the capability for any customer user anyway.
 */
final class ImpersonationPolicy
{
    public const FORBIDDEN = [
        // the profile is read-only; passwords, MFA, passkeys, sessions, tokens of the target
        'updateMe', 'listMySessions', 'revokeMySession', 'revokeOtherSessions', 'getMfaStatus', 'startTotpEnrollment', 'verifyTotpEnrollment', 'disableTotp',
        'regenerateRecoveryCodes', 'listPasskeys', 'registerPasskey', 'getPasskeyRegistrationOptions', 'deletePasskey', 'listLoginHistory', 'getNotificationSettings', 'setNotificationSettings', 'getMyVulnerabilityDigest', 'setMyVulnerabilityDigest',
        'listApiTokens', 'createApiToken', 'revokeApiToken', 'createAiKey', 'revokeAiKey',
        // proofs the operator must never produce on behalf of somebody else
        'reauth', 'getReauthPasskeyOptions', 'createApprovalChallenge',
        // payment methods, payment page, customer portal
        'createCheckoutSession', 'createBillingPortalSession',
        // account and customer deletion, members and owners
        'deleteCustomer', 'removeCustomerUser', 'updateCustomerUser', 'inviteCustomerUser', 'removeSubscriptionMember', 'updateSubscriptionMember', 'addSubscriptionMember', 'acceptInvitation', 'createCustomerUserPasswordLink', 'getCustomerUser', 'createSubscriptionMemberPasswordLink', 'createOperatorPasswordLink', 'getSubscriptionMember', 'getOperator', 'updateOperator', 'removeOperator',
        // no second impersonation, no support grants on behalf of the customer
        'createImpersonation', 'approveSupportAccessGrant', 'revokeSupportAccessGrant', 'createSupportAccessGrant',
    ];
}
