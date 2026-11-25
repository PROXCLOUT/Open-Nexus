<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Security extras and operations (WordPress toolkit).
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
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
