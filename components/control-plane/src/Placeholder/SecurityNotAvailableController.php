<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Fortress (Phase 3 part B): sign-in security (MFA, passkeys, sessions, API tokens, re-authentication, approval challenge), security centre (rules, exceptions, findings, quarantine, evidence),
 * support access, subscription security settings, audit chain and export, backup download.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is enforced first by `CapabilityListener`; public operations answer without sign-in.
 */
final class SecurityNotAvailableController
{
    #[Op('POST', '/auth/mfa/verify', 'verifyMfa', 'public')]
    #[Op('POST', '/auth/passkey/options', 'getPasskeyLoginOptions', 'public')]
    #[Op('POST', '/auth/passkey/verify', 'verifyPasskeyLogin', 'public')]
    #[Op('POST', '/auth/reauth', 'reauth', 'authenticated')]
    #[Op('POST', '/auth/reauth/passkey-options', 'getReauthPasskeyOptions', 'authenticated')]
    #[Op('POST', '/auth/approval-challenge', 'createApprovalChallenge', 'authenticated')]
    #[Op('GET', '/me/sessions', 'listMySessions', 'authenticated')]
    #[Op('POST', '/me/sessions/revoke-others', 'revokeOtherSessions', 'authenticated')]
    #[Op('DELETE', '/me/sessions/{sessionId}', 'revokeMySession', 'authenticated')]
    #[Op('GET', '/me/login-history', 'listLoginHistory', 'authenticated')]
    #[Op('GET', '/me/mfa', 'getMfaStatus', 'authenticated')]
    #[Op('POST', '/me/mfa/totp', 'startTotpEnrollment', 'authenticated')]
    #[Op('DELETE', '/me/mfa/totp', 'disableTotp', 'authenticated')]
    #[Op('POST', '/me/mfa/totp/verify', 'verifyTotpEnrollment', 'authenticated')]
    #[Op('POST', '/me/mfa/recovery-codes', 'regenerateRecoveryCodes', 'authenticated')]
    #[Op('GET', '/me/passkeys', 'listPasskeys', 'authenticated')]
    #[Op('POST', '/me/passkeys', 'registerPasskey', 'authenticated')]
    #[Op('POST', '/me/passkeys/options', 'getPasskeyRegistrationOptions', 'authenticated')]
    #[Op('DELETE', '/me/passkeys/{passkeyId}', 'deletePasskey', 'authenticated')]
    #[Op('GET', '/me/tokens', 'listApiTokens', 'authenticated')]
    #[Op('POST', '/me/tokens', 'createApiToken', 'authenticated')]
    #[Op('DELETE', '/me/tokens/{tokenId}', 'revokeApiToken', 'authenticated')]
    #[Op('GET', '/subscriptions/{subscriptionId}/security-settings', 'getSubscriptionSecuritySettings', 'subscription.security.manage')]
    #[Op('PUT', '/subscriptions/{subscriptionId}/security-settings', 'setSubscriptionSecuritySettings', 'subscription.security.manage')]
    #[Op('POST', '/backups/{backupId}/download', 'downloadBackup', 'backup.manage')]
    #[Op('GET', '/security/overview', 'getSecurityOverview', 'security.read')]
    #[Op('GET', '/security/rules', 'listSecurityRules', 'security.read')]
    #[Op('PUT', '/security/rules/{ruleId}/mode', 'setSecurityRuleMode', 'security.rules.manage')]
    #[Op('GET', '/system/policy-exceptions', 'listPolicyExceptions', 'security.exceptions.manage')]
    #[Op('POST', '/system/policy-exceptions', 'createPolicyException', 'security.exceptions.manage')]
    #[Op('GET', '/system/policy-exceptions/{exceptionId}', 'getPolicyException', 'security.exceptions.manage')]
    #[Op('DELETE', '/system/policy-exceptions/{exceptionId}', 'revokePolicyException', 'security.exceptions.manage')]
    #[Op('GET', '/security/findings', 'listSecurityFindings', 'security.read')]
    #[Op('GET', '/security/findings/{findingId}', 'getSecurityFinding', 'security.read')]
    #[Op('POST', '/security/findings/{findingId}/acknowledge', 'acknowledgeFinding', 'security.manage')]
    #[Op('POST', '/security/findings/{findingId}/resolve', 'resolveFinding', 'security.manage')]
    #[Op('POST', '/security/findings/{findingId}/remediate', 'remediateFinding', 'security.manage')]
    #[Op('POST', '/projects/{projectId}/quarantine', 'quarantineProject', 'security.quarantine')]
    #[Op('POST', '/projects/{projectId}/quarantine/release', 'releaseProjectQuarantine', 'security.quarantine.release')]
    #[Op('POST', '/subscriptions/{subscriptionId}/quarantine', 'quarantineSubscription', 'security.quarantine')]
    #[Op('POST', '/subscriptions/{subscriptionId}/quarantine/release', 'releaseSubscriptionQuarantine', 'security.quarantine.release')]
    #[Op('POST', '/system/nodes/{nodeId}/quarantine', 'quarantineNode', 'security.quarantine')]
    #[Op('POST', '/system/nodes/{nodeId}/quarantine/release', 'releaseNodeQuarantine', 'security.quarantine.release')]
    #[Op('GET', '/security/quarantines', 'listQuarantines', 'security.read')]
    #[Op('GET', '/security/quarantines/{quarantineId}', 'getQuarantine', 'security.read')]
    #[Op('POST', '/security/quarantines/{quarantineId}/decision', 'decideQuarantineRelease', 'security.quarantine.release')]
    #[Op('GET', '/security/evidence', 'listEvidence', 'security.evidence.read')]
    #[Op('POST', '/security/evidence/{evidenceId}/download', 'downloadEvidence', 'security.evidence.read')]
    #[Op('GET', '/subscriptions/{subscriptionId}/support-access', 'listSupportAccessGrants', 'support.access.manage')]
    #[Op('POST', '/subscriptions/{subscriptionId}/support-access', 'createSupportAccessGrant', 'support.access.manage')]
    #[Op('POST', '/subscriptions/{subscriptionId}/support-access/{grantId}/approve', 'approveSupportAccessGrant', 'support.access.manage')]
    #[Op('DELETE', '/subscriptions/{subscriptionId}/support-access/{grantId}', 'revokeSupportAccessGrant', 'support.access.manage')]
    #[Op('GET', '/system/audit/verify', 'verifyAudit', 'system.read')]
    #[Op('GET', '/system/audit/checkpoints', 'listAuditCheckpoints', 'system.read')]
    #[Op('GET', '/system/audit/export', 'getAuditExport', 'system.read')]
    #[Op('PUT', '/system/audit/export', 'setAuditExport', 'audit.manage')]
    #[Op('POST', '/system/audit/export/test', 'testAuditExport', 'audit.manage')]
    #[Op('GET', '/subscriptions/{subscriptionId}/audit', 'listSubscriptionAudit', 'subscription.audit.read')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
