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
    #[Op('POST', '/backups/{backupId}/download', 'downloadBackup', 'backup.manage')]
    #[Op('POST', '/security/evidence/{evidenceId}/download', 'downloadEvidence', 'security.evidence.read')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
