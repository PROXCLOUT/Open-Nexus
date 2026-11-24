<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Security extras and operations (WAF, intrusion prevention, malware, WordPress, backup targets and policies, monitoring, situation centre, live metrics).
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
