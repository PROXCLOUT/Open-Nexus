<?php

declare(strict_types=1);

namespace App\Stack;

use App\Api\ProblemException;
use App\Entity\Stack;
use App\Job\JobFailure;
use App\Nexusd\NexusdException;

/**
 * nexusd's errors for stacks (contracts/nexusd-ops.md, "Eigene Compose-Stacks") as clear failures of the job: a stable code of the panel
 * (`stack.*`), scalar params for the text, and for the two errors the operator fixes on the server the EXACT command to run there.
 * Never values: `variables` lists `service.NAME`, never what they hold.
 */
final class StackErrors
{
    /** nexusd code => code of the panel */
    private const RENAMED = [
        'image.not_approved' => 'stack.image_not_approved',
        'build.failed' => 'stack.build_failed',
        'build.timeout' => 'stack.build_timeout',
        'build.oom' => 'stack.build_oom',
        'build.queue_full' => 'stack.build_queue_full',
        'image.too_large' => 'stack.image_too_large',
        'image.registry_forbidden' => 'stack.image_registry_forbidden',
        'image.pull_failed' => 'stack.image_pull_failed',
        'image.digest_mismatch' => 'stack.image_digest_mismatch',
        'policy.violation' => 'stack.policy_violation',
        'host.modules_not_blocked' => 'stack.host_not_ready',
        'incus.oci_unsupported' => 'stack.oci_unsupported',
        'container.volume_invalid' => 'stack.volume_invalid',
        'port.forbidden' => 'stack.ports_forbidden',
    ];

    /** The marker of an unfinished build: `backend.error` with `params.reason: "build_running"` (the build runs on, a new call finds it) */
    public static function isBuildRunning(NexusdException $e): bool
    {
        return $e->errorCode === 'backend.error' && ($e->params['reason'] ?? null) === 'build_running';
    }

    /** @return array{code: string, params: array<string, scalar|null>, images: list<string>} */
    public static function describe(NexusdException $e, Stack $stack): array
    {
        $p = $e->params;
        $images = [];
        $params = [];
        $code = self::RENAMED[$e->errorCode] ?? $e->errorCode;
        switch ($e->errorCode) {
            case 'image.not_approved':
                $images = self::strings($p['images'] ?? (isset($p['image']) ? [$p['image']] : []));
                $params = ['count' => count($images), 'images' => implode(', ', $images), 'command' => $images === [] ? 'sudo opennexus images approve' : StackRefs::imagesCommand($images)];
                isset($p['list']) && $params['list'] = (string) $p['list'];
                break;
            case 'stack.not_approved':
                $params = ['reason' => (string) ($p['reason'] ?? ''), 'stackId' => $stack->stackId(), 'command' => StackRefs::approveCommand($stack)];
                break;
            case 'stack.ref_not_allowed':
                $params = ['ref' => (string) ($p['ref'] ?? ''), 'rule' => (string) ($p['rule'] ?? $stack->getRef())];
                break;
            case 'stack.variables_missing':
                $list = self::strings(is_string($p['variables'] ?? null) ? explode(',', $p['variables']) : ($p['variables'] ?? []));
                $params = ['variables' => implode(', ', $list), 'count' => count($list)];
                break;
            case 'stack.fetch_failed':
                $params = ['reason' => (string) ($p['reason'] ?? ''), 'detail' => mb_substr((string) ($p['detail'] ?? $e->getMessage()), 0, 300)];
                break;
            case 'build.failed':
            case 'build.oom':
            case 'build.timeout':
                $params = ['service' => (string) ($p['service'] ?? ''), 'reason' => (string) ($p['reason'] ?? '')];
                break;
            case 'image.too_large':
                $params = ['reason' => (string) ($p['reason'] ?? '')];
                break;
            case 'policy.violation':
                $params = ['rules' => is_array($p['rules'] ?? null) ? implode(', ', self::strings($p['rules'])) : (string) ($p['rules'] ?? '')];
                break;
            case 'backend.error':
                // not set up on the server: `--stack-fetch-image` / `--stack-build-image` missing (nexusd answers before it changed anything)
                if (in_array($p['reason'] ?? null, ['fetch', 'build'], true)) {
                    $code = 'stack.not_configured';
                    $params = ['reason' => (string) $p['reason']];
                }
                break;
            case 'stack.host_key_mismatch':
            case 'stack.key_missing':
            case 'stack.commit_unsigned':
            case 'stack.fetch_too_large':
                break;
            default:
                $params = [];
        }

        return ['code' => $code, 'params' => $params, 'images' => $images];
    }

    /** Is this an error of the stack pipeline (everything else, e.g. an unreachable node, keeps the generic handling of jobs)? */
    public static function handles(NexusdException $e): bool
    {
        return isset(self::RENAMED[$e->errorCode]) || str_starts_with($e->errorCode, 'stack.') || ($e->errorCode === 'backend.error' && in_array($e->params['reason'] ?? null, ['fetch', 'build'], true));
    }

    /** The failure of a job for a nexusd error (the images stay in the revision's error; the job carries the scalars). Never retried: a security answer or a build is not repeated blindly. */
    public static function failure(NexusdException $e, Stack $stack): JobFailure
    {
        $d = self::describe($e, $stack);

        return new JobFailure($d['code'], $d['params']);
    }

    /** The answer of an API call that asked nexusd directly (key, status, logs): the same codes, with a status the client can use. */
    public static function problem(NexusdException $e, Stack $stack): \Throwable
    {
        if (!self::handles($e)) {
            return $e;
        }
        $d = self::describe($e, $stack);

        return new ProblemException(in_array($e->errorCode, ['stack.host_key_mismatch', 'stack.fetch_failed'], true) ? 502 : (str_ends_with($e->errorCode, '.not_found') ? 404 : 409), $d['code'], $d['params']);
    }

    /** @param mixed $list @return list<string> */
    private static function strings(mixed $list): array
    {
        return is_array($list) ? array_values(array_unique(array_map(static fn ($v): string => mb_substr((string) $v, 0, 300), array_filter($list, 'is_scalar')))) : [];
    }
}
