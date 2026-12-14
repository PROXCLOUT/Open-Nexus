<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Api\ProblemException;
use App\Nexusd\NexusdException;

/**
 * Error codes of the hosting operations of nexusd (contracts/nexusd-ops.md, "Fehlercodes dieser Operationen") and the status they have in the API.
 * Everything else stays a `NexusdException` (the exception listener turns it into 502 `nexusd.error`).
 */
final class HostingErrors
{
    private const STATUS = [
        'files.path_invalid' => 422, 'files.path_denied' => 403, 'files.not_found' => 404, 'files.conflict' => 409, 'files.exists' => 409, 'files.too_large' => 413,
        'files.not_text' => 415, 'files.archive_unsafe' => 422, 'files.mode_invalid' => 422,
        'ssh.key_invalid' => 422, 'ssh.login_exists' => 409, 'terminal.limit' => 409, 'cell.quarantined' => 409,
        'runtime.version_unavailable' => 422, 'runtime.version_eol' => 422, 'runtime.extension_forbidden' => 422, 'runtime.command_invalid' => 422, 'runtime.start_undetected' => 422, 'upload.not_found' => 404,
        'package.integrity_mismatch' => 409, 'package.snapshot_unknown' => 422, 'package.not_deactivated' => 409, 'package.not_found' => 404,
        'dns.record_invalid' => 422,
        // container services (ADR-0028): the API answers 422 where nexusd's 400 is a validation of the request, 409 for state
        'image.registry_forbidden' => 422, 'image.unsupported_platform' => 422, 'image.too_large' => 422, 'image.operator_only' => 403, 'image.template_required' => 422, 'image.not_approved' => 409, 'image.pull_failed' => 409, 'image.digest_mismatch' => 409,
        'platform.image_unpinned' => 422, 'incus.oci_unsupported' => 409, 'host.modules_not_blocked' => 409, 'terminal.no_shell' => 409, 'container.volume_invalid' => 422, 'container.runtime_unsupported_tier' => 409,
        'dns.zone_exists' => 409, 'mail.grace_period_active' => 409, 'mail.quarantine_not_found' => 404, 'ingress.origin_forbidden' => 422,
    ];

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    public static function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (NexusdException $e) {
            throw self::map($e) ?? $e;
        }
    }

    public static function map(NexusdException $e): ?ProblemException
    {
        return isset(self::STATUS[$e->errorCode]) ? new ProblemException(self::STATUS[$e->errorCode], $e->errorCode) : null;
    }
}
