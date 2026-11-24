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
    #[Op('GET', '/sites/{domainId}/waf', 'getSiteWaf', 'waf.read')]
    #[Op('PATCH', '/sites/{domainId}/waf', 'updateSiteWaf', 'waf.manage')]
    #[Op('GET', '/sites/{domainId}/waf/exclusions', 'listWafExclusions', 'waf.read')]
    #[Op('POST', '/sites/{domainId}/waf/exclusions', 'createWafExclusion', 'waf.manage')]
    #[Op('PATCH', '/sites/{domainId}/waf/exclusions/{exclusionId}', 'updateWafExclusion', 'waf.manage')]
    #[Op('DELETE', '/sites/{domainId}/waf/exclusions/{exclusionId}', 'deleteWafExclusion', 'waf.manage')]
    #[Op('GET', '/system/waf', 'getSystemWaf', 'waf.system.read')]
    #[Op('PATCH', '/system/waf', 'updateSystemWaf', 'waf.system.manage')]
    #[Op('GET', '/system/waf/rules', 'listWafCustomRules', 'waf.system.read')]
    #[Op('POST', '/system/waf/rules', 'createWafCustomRule', 'waf.system.manage')]
    #[Op('POST', '/system/waf/rules/validate', 'validateWafCustomRule', 'waf.system.manage')]
    #[Op('POST', '/system/waf/rules/dry-run', 'dryRunWafCustomRule', 'waf.system.manage')]
    #[Op('GET', '/system/waf/rules/{wafRuleId}', 'getWafCustomRule', 'waf.system.read')]
    #[Op('PATCH', '/system/waf/rules/{wafRuleId}', 'updateWafCustomRule', 'waf.system.manage')]
    #[Op('DELETE', '/system/waf/rules/{wafRuleId}', 'deleteWafCustomRule', 'waf.system.manage')]
    #[Op('POST', '/system/waf/rules/{wafRuleId}/activate', 'activateWafCustomRule', 'waf.system.manage')]
    #[Op('POST', '/system/waf/rules/{wafRuleId}/deactivate', 'deactivateWafCustomRule', 'waf.system.manage')]
    #[Op('GET', '/waf/rule-catalog', 'listWafRuleCatalog', 'waf.read')]
    #[Op('GET', '/waf/events', 'listWafEvents', 'waf.read')]
    #[Op('GET', '/waf/events/summary', 'getWafSummary', 'waf.read')]
    #[Op('GET', '/system/intrusion-prevention', 'getIntrusionPrevention', 'ips.read')]
    #[Op('PATCH', '/system/intrusion-prevention', 'updateIntrusionPrevention', 'ips.manage')]
    #[Op('POST', '/system/intrusion-prevention/engine', 'switchIntrusionPreventionEngine', 'ips.manage')]
    #[Op('GET', '/system/intrusion-prevention/status', 'getIntrusionPreventionStatus', 'ips.read')]
    #[Op('GET', '/system/intrusion-prevention/scenarios', 'listIpsScenarios', 'ips.read')]
    #[Op('PATCH', '/system/intrusion-prevention/scenarios/{scenarioId}', 'updateIpsScenario', 'ips.manage')]
    #[Op('GET', '/system/intrusion-prevention/decisions', 'listIpsDecisions', 'ips.read')]
    #[Op('POST', '/system/intrusion-prevention/decisions', 'createIpsDecision', 'ips.manage')]
    #[Op('DELETE', '/system/intrusion-prevention/decisions/{decisionId}', 'deleteIpsDecision', 'ips.manage')]
    #[Op('GET', '/system/intrusion-prevention/stats', 'getIpsStats', 'ips.read')]
    #[Op('GET', '/malware/overview', 'getMalwareOverview', 'malware.read')]
    #[Op('GET', '/malware/scans', 'listMalwareScans', 'malware.read')]
    #[Op('POST', '/malware/scans', 'createMalwareScan', 'malware.scan')]
    #[Op('GET', '/malware/scans/{scanId}', 'getMalwareScan', 'malware.read')]
    #[Op('POST', '/malware/scans/{scanId}/cancel', 'cancelMalwareScan', 'malware.scan')]
    #[Op('GET', '/malware/scans/{scanId}/report', 'getMalwareScanReport', 'malware.read')]
    #[Op('GET', '/malware/scans/{scanId}/findings', 'listMalwareScanFindings', 'malware.read')]
    #[Op('POST', '/malware/scans/{scanId}/report/export', 'exportMalwareScanReport', 'malware.read')]
    #[Op('GET', '/malware/schedules', 'listMalwareSchedules', 'malware.read')]
    #[Op('POST', '/malware/schedules', 'createMalwareSchedule', 'malware.manage')]
    #[Op('GET', '/malware/schedules/{scheduleId}', 'getMalwareSchedule', 'malware.read')]
    #[Op('PATCH', '/malware/schedules/{scheduleId}', 'updateMalwareSchedule', 'malware.manage')]
    #[Op('DELETE', '/malware/schedules/{scheduleId}', 'deleteMalwareSchedule', 'malware.manage')]
    #[Op('POST', '/malware/schedules/{scheduleId}/run', 'runMalwareSchedule', 'malware.scan')]
    #[Op('GET', '/malware/quarantine', 'listMalwareQuarantine', 'malware.read')]
    #[Op('GET', '/malware/quarantine/{quarantineFileId}', 'getMalwareQuarantineFile', 'malware.read')]
    #[Op('DELETE', '/malware/quarantine/{quarantineFileId}', 'deleteMalwareQuarantineFile', 'malware.quarantine.manage')]
    #[Op('POST', '/malware/quarantine/{quarantineFileId}/restore', 'restoreMalwareQuarantineFile', 'malware.quarantine.manage')]
    #[Op('GET', '/malware/allowlist', 'listMalwareAllowlist', 'malware.read')]
    #[Op('POST', '/malware/allowlist', 'createMalwareAllowlistEntry', 'malware.manage')]
    #[Op('DELETE', '/malware/allowlist/{allowlistId}', 'deleteMalwareAllowlistEntry', 'malware.manage')]
    #[Op('GET', '/system/malware', 'getSystemMalware', 'malware.system.read')]
    #[Op('PATCH', '/system/malware', 'updateSystemMalware', 'malware.system.manage')]
    #[Op('GET', '/system/malware/status', 'getMalwareEngineStatus', 'malware.system.read')]
    #[Op('POST', '/system/malware/signatures/update', 'updateMalwareSignatures', 'malware.system.manage')]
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
