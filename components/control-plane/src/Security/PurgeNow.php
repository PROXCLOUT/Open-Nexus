<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;

/**
 * "Endgültig löschen" for operators (ADR-0021 addendum): delete for good, skipping the retention period. Capability `system.purge`
 * (Administrator; never Support, Technician, Read-only, tokens or service accounts), re-authentication, a reason, the typed name of
 * the resource. Where the data lives in a cell or in the mail cell, nexusd still wants the second signature, over its own operation
 * (`cell.purge_now`, `mail.purge_now`): the signature of the normal purge is no approval to skip the grace period.
 */
final class PurgeNow
{
    public const CAPABILITY = 'system.purge';

    /**
     * The reason of the operator, if given (3-500 characters; a wrong length is `422 validation.failed`). Whether one is *required* is the policy of the
     * operator (`settings.deletion.requireReason`, {@see DeletionPolicy}), enforced by the SecurityGate before the controller runs; without a reason the
     * audit entry carries an empty `purge_reason`.
     *
     * @throws ProblemException 422 validation.failed (reason)
     */
    public static function reason(Body $body): string
    {
        return trim((string) $body->optionalString('reason', 3, 500));
    }

    /**
     * The name must be typed again (UI and API alike): a script cannot purge by accident. Checked only when the request executes (the plan needs no name).
     *
     * @throws ProblemException 422 validation.failed (confirmName)
     */
    public static function assertName(Body $body, string $expected): void
    {
        if (!$body->confirmed()) {
            return;
        }
        $given = $body->optionalString('confirmName', 1, 255);
        $given !== null && hash_equals(mb_strtolower($expected), mb_strtolower(trim($given))) || throw ProblemException::invalid('confirmName', 'must equal the name of the resource');
    }

    /**
     * Full audit event `<kind>.purged`: actor, reason, kind; visible to the customer (metadata `purge_reason`, `purged_kind`, `name`).
     *
     * @param array<string, mixed> $extra
     */
    public static function audit(Audit $audit, string $actor, string $event, string $target, string $name, string $reason, ?string $customerId, ?string $subscriptionId, ?string $projectId = null, array $extra = []): void
    {
        $audit->recordIds($actor, $event, $target, ['name' => $name, 'purge_reason' => $reason, 'purged_kind' => substr($event, 0, -strlen('.purged')), 'immediate' => true] + $extra, $customerId, $subscriptionId, $projectId);
    }
}
