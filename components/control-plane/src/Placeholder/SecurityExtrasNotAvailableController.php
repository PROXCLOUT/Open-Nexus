<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Security extras and operations (WAF, intrusion prevention, malware, WordPress, backup targets and policies, monitoring, vulnerabilities, situation centre, live metrics).
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is enforced first by `CapabilityListener`; operations of agents authenticate themselves later.
 */
final class SecurityExtrasNotAvailableController
{
    #[Op('GET', '/environments/{environmentId}/wordpress', 'listWordpressInstalls', 'wordpress.read')]
    #[Op('POST', '/environments/{environmentId}/wordpress', 'installWordpress', 'wordpress.manage')]
    #[Op('POST', '/environments/{environmentId}/wordpress/scan', 'scanWordpress', 'wordpress.read')]
    #[Op('GET', '/environments/{environmentId}/wordpress/{installId}', 'getWordpressInstall', 'wordpress.read')]
    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/updates', 'updateWordpress', 'wordpress.manage')]
    #[Op('PATCH', '/environments/{environmentId}/wordpress/{installId}/plugins/{pluginSlug}', 'updateWordpressPlugin', 'wordpress.manage')]
    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/clone-to-staging', 'cloneWordpressToStaging', 'wordpress.manage')]
    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/maintenance', 'setWordpressMaintenance', 'wordpress.manage')]
    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/reset-admin-password', 'resetWordpressAdminPassword', 'wordpress.manage')]
    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/search-replace', 'searchReplaceWordpress', 'wordpress.manage')]
    #[Op('POST', '/environments/{environmentId}/wordpress/{installId}/hardening', 'applyWordpressHardening', 'wordpress.manage')]
    #[Op('GET', '/system/backup-targets', 'listBackupTargets', 'backuptarget.read')]
    #[Op('POST', '/system/backup-targets', 'createBackupTarget', 'backuptarget.manage')]
    #[Op('GET', '/system/backup-targets/{backupTargetId}', 'getBackupTarget', 'backuptarget.read')]
    #[Op('PATCH', '/system/backup-targets/{backupTargetId}', 'updateBackupTarget', 'backuptarget.manage')]
    #[Op('DELETE', '/system/backup-targets/{backupTargetId}', 'deleteBackupTarget', 'backuptarget.manage')]
    #[Op('POST', '/system/backup-targets/{backupTargetId}/test', 'testBackupTarget', 'backuptarget.manage')]
    #[Op('GET', '/system/backup-targets/{backupTargetId}/repository', 'getResticRepository', 'backuptarget.read')]
    #[Op('POST', '/system/backup-targets/{backupTargetId}/repository/check', 'checkResticRepository', 'backuptarget.manage')]
    #[Op('GET', '/storage/overview', 'getStorageOverview', 'backuptarget.read')]
    #[Op('GET', '/backup-policies', 'listBackupPolicies', 'backup.read')]
    #[Op('POST', '/backup-policies', 'createBackupPolicy', 'backup.manage')]
    #[Op('GET', '/backup-policies/available-targets', 'listAvailableBackupTargets', 'backup.read')]
    #[Op('GET', '/backup-policies/{backupPolicyId}', 'getBackupPolicy', 'backup.read')]
    #[Op('PATCH', '/backup-policies/{backupPolicyId}', 'updateBackupPolicy', 'backup.manage')]
    #[Op('DELETE', '/backup-policies/{backupPolicyId}', 'deleteBackupPolicy', 'backup.manage')]
    #[Op('POST', '/backup-policies/{backupPolicyId}/retention-preview', 'previewBackupRetention', 'backup.read')]
    #[Op('POST', '/backup-policies/{backupPolicyId}/run', 'runBackupPolicy', 'backup.manage')]
    #[Op('GET', '/backups/{backupId}/files', 'listBackupFiles', 'backup.manage')]
    #[Op('GET', '/restore-tests', 'listRestoreTests', 'backup.read')]
    #[Op('GET', '/vulnerabilities/summary', 'getVulnerabilitySummary', 'vulnerability.read')]
    #[Op('GET', '/vulnerabilities', 'listVulnerabilities', 'vulnerability.read')]
    #[Op('GET', '/vulnerabilities/{cveId}', 'getVulnerability', 'vulnerability.read')]
    #[Op('GET', '/vulnerabilities/{cveId}/affected', 'listVulnerabilityAffected', 'vulnerability.read')]
    #[Op('PUT', '/vulnerabilities/{cveId}/mitigation', 'setVulnerabilityMitigation', 'vulnerability.manage')]
    #[Op('POST', '/vulnerabilities/{cveId}/accept-risk', 'acceptVulnerabilityRisk', 'vulnerability.accept')]
    #[Op('GET', '/system/vulnerability-feeds', 'getVulnerabilityFeeds', 'vulnerability.feed.read')]
    #[Op('PATCH', '/system/vulnerability-feeds', 'updateVulnerabilityFeeds', 'vulnerability.feed.manage')]
    #[Op('POST', '/system/vulnerability-feeds/sync', 'syncVulnerabilityFeeds', 'vulnerability.feed.manage')]
    #[Op('GET', '/me/vulnerability-digest', 'getMyVulnerabilityDigest', 'vulnerability.read')]
    #[Op('PUT', '/me/vulnerability-digest', 'setMyVulnerabilityDigest', 'vulnerability.read')]
    #[Op('GET', '/security/threat-map', 'getThreatMap', 'security.read')]
    #[Op('GET', '/security/threat-map/origins/{originId}', 'getThreatOrigin', 'security.read')]
    #[Op('GET', '/security/ip/{ip}', 'getSecurityIp', 'security.ip.read')]
    #[Op('GET', '/security/live', 'streamSecurityLive', 'security.read')]
    #[Op('POST', '/security/situation-report', 'createSituationReport', 'security.read')]
    #[Op('GET', '/security/anomalies', 'listSecurityAnomalies', 'security.read')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
