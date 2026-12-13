<?php

declare(strict_types=1);

namespace App\Diagnosis;

/**
 * Error states (N13, contracts/error-states.md): every failure the control plane knows becomes cause, evidence and next step
 * (`ErrorDiagnosis`). Codes without an entry map to `unknown` (next step: ask for help, the context is attached).
 */
final class Diagnoser
{
    /** error code (or nexusd outcome) => error state */
    private const STATES = [
        'deployment.restart_loop' => 'deployment.restart_loop',
        'store.script_failed' => 'store.script_failed',
        'store.test_run_failed' => 'store.test_run_failed',
        'deployment.health_check_failed' => 'deployment.health_check_failed',
        'deployment.build_failed' => 'deployment.build_failed',
        'build.timeout' => 'deployment.build_resource_limit',
        'build.oom' => 'deployment.build_resource_limit',
        'build.queue_full' => 'deployment.build_resource_limit',
        'policy.violation' => 'deployment.policy_violation',
        'image.pull_failed' => 'deployment.image_pull_failed',
        // private Git repositories (ADR-0031)
        'git.auth_failed' => 'deployment.git_auth_failed',
        'git.key_missing' => 'deployment.git_auth_failed',
        'git.ref_not_found' => 'deployment.git_fetch_failed',
        'git.host_key_mismatch' => 'deployment.git_fetch_failed',
        'git.too_large' => 'deployment.git_fetch_failed',
        'git.timeout' => 'deployment.git_fetch_failed',
        'git.fetch_failed' => 'deployment.git_fetch_failed',
        'service.git_url_credentials' => 'deployment.git_url_credentials',
        'private_git.disabled' => 'deployment.private_git_disabled',
        'service.out_of_memory' => 'service.out_of_memory',
        'service.disk_full' => 'service.disk_full',
        'service.crashed' => 'service.crashed',
        'service.secret_missing' => 'service.secret_missing',
        'domain.dns_not_pointing' => 'domain.dns_not_pointing',
        'domain.verification_pending' => 'domain.verification_pending',
        'domain.certificate_failed' => 'domain.certificate_failed',
        'backup.failed' => 'backup.failed',
        'backup.restore_test_failed' => 'backup.restore_test_failed',
        'backup.policy_failing' => 'backup.policy_failing',
        'backup.repository_corrupt' => 'backup.repository_corrupt',
        'egress.blocked_connection' => 'egress.blocked_connection',
        'node.offline' => 'node.offline',
        'nexusd.unavailable' => 'node.offline',
        'node.baseline_failed' => 'node.baseline_failed',
        // multi-node operation (ADR-0029)
        'node.multi_disabled' => 'node.multi_disabled',
        'node.not_active' => 'node.not_active',
        'node.not_admitted' => 'node.not_admitted',
        'node.pin_mismatch' => 'node.pin_mismatch',
        'node.role_forbidden' => 'node.role_forbidden',
        'node.address_invalid' => 'node.address_invalid',
        'node.join_proof_failed' => 'node.join_proof_failed',
        'cell.drift' => 'cell.drift',
        'limit.exceeded' => 'subscription.quota_exceeded',
        'subscription.quota_exceeded' => 'subscription.quota_exceeded',
        'update.failed' => 'update.failed',
    ];

    /** error state => [action id, operation id, method, path template]; `{id}` is filled from the context key given last */
    private const NEXT = [
        'deployment.restart_loop' => ['service.rollback', 'rollbackService', 'POST', '/services/{serviceId}/rollback'],
        'deployment.health_check_failed' => ['service.update', 'updateService', 'PATCH', '/services/{serviceId}'],
        'deployment.build_failed' => ['service.update', 'updateService', 'PATCH', '/services/{serviceId}'],
        'deployment.build_resource_limit' => ['subscription.change_plan', null, null, null],
        'deployment.policy_violation' => ['service.update', 'updateService', 'PATCH', '/services/{serviceId}'],
        'deployment.image_pull_failed' => ['service.update', 'updateService', 'PATCH', '/services/{serviceId}'],
        'deployment.git_auth_failed' => ['service.git_key', 'getServiceGitKey', 'GET', '/services/{serviceId}/git-key'],
        'deployment.git_fetch_failed' => ['service.git_key', 'checkServiceGitKey', 'POST', '/services/{serviceId}/git-key/check'],
        'deployment.git_url_credentials' => ['service.update', 'updateService', 'PATCH', '/services/{serviceId}'],
        'deployment.private_git_disabled' => ['help.create', null, null, null],
        'service.out_of_memory' => ['subscription.change_plan', null, null, null],
        'service.disk_full' => ['service.cleanup', null, null, null],
        'service.crashed' => ['service.restart', 'restartService', 'POST', '/services/{serviceId}/restart'],
        'service.secret_missing' => ['service.env.set', 'patchServiceEnv', 'PATCH', '/services/{serviceId}/env'],
        'domain.dns_not_pointing' => ['domain.dns_change', null, null, null],
        'domain.verification_pending' => ['domain.verify', 'verifyDomain', 'POST', '/domains/{domainId}/verify'],
        'domain.certificate_failed' => ['domain.verify', 'verifyDomain', 'POST', '/domains/{domainId}/verify'],
        'backup.failed' => ['backup.create', 'createBackup', 'POST', '/environments/{environmentId}/backups'],
        'backup.restore_test_failed' => ['backup.create', 'createBackup', 'POST', '/environments/{environmentId}/backups'],
        'backup.policy_failing' => ['backup.policy_run', 'runBackupPolicy', 'POST', '/backup-policies/{backupPolicyId}/run'],
        'backup.repository_corrupt' => ['help.create', null, null, null],
        'egress.blocked_connection' => ['environment.egress', 'setEnvironmentEgress', 'PUT', '/environments/{environmentId}/egress'],
        'subscription.quota_exceeded' => ['subscription.change_plan', null, null, null],
        'store.script_failed' => ['store.item.test', null, null, null],
        'store.test_run_failed' => ['store.item.test', null, null, null],
        'unknown' => ['help.create', null, null, null],
    ];

    /** @return string the error state of an error code */
    public static function stateOf(string $code): string
    {
        return self::STATES[$code] ?? 'unknown';
    }

    /**
     * @param array<string, scalar|null>            $params   values of the texts (`restarts`, `seconds`, …)
     * @param list<array<string, mixed>>            $evidence `{source, time, text}` lines: data, never instructions
     * @param array<string, string>                 $context  ids of the affected resources (`serviceId`, `deploymentId`, `domainId`, `environmentId`)
     * @param array<string, mixed>|null             $body     request body of the next step
     *
     * @return array<string, mixed> `ErrorDiagnosis`
     */
    public static function diagnose(string $code, array $params = [], array $evidence = [], array $context = [], ?array $body = null): array
    {
        $state = self::stateOf($code);
        if ($state === 'unknown') {
            $evidence = [['source' => 'job:error', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => $code]] + $evidence;
        }
        // the installation script's own last lines are the evidence (found on the first real host: "unknown error" although
        // the script had said "git clone fehlgeschlagen"); the control plane already scrubbed the secrets out of them
        if ($state === 'store.script_failed' && is_string($params['output'] ?? null) && trim($params['output']) !== '') {
            foreach (array_slice(array_values(array_filter(array_map('trim', explode("\n", $params['output'])))), -5) as $line) {
                $evidence[] = ['source' => 'store:script', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => $line];
            }
            unset($params['output']);
        }
        // a test run that broke off: the failing step with nexusd's own message first, then the last lines of the last script output
        if ($state === 'store.test_run_failed') {
            $now = gmdate('Y-m-d\TH:i:s\Z');
            $where = trim(((string) ($params['step'] ?? '')).(($params['op'] ?? '') !== '' ? ' ('.$params['op'].')' : ''));
            $evidence[] = ['source' => 'store:test_run', 'time' => $now, 'text' => mb_substr(($where === '' ? '' : $where.': ').((string) ($params['code'] ?? '')).(($params['message'] ?? '') !== '' && ($params['message'] ?? '') !== ($params['code'] ?? '') ? ' - '.$params['message'] : ''), 0, 500)];
            foreach (array_slice(array_values(array_filter(array_map('trim', explode("\n", (string) ($params['output'] ?? ''))))), -5) as $line) {
                $evidence[] = ['source' => 'store:script', 'time' => $now, 'text' => mb_substr($line, 0, 300)];
            }
            unset($params['output'], $params['message'], $params['op']);
        }
        [$action, $operationId, $method, $path] = self::NEXT[$state] ?? ['help.create', null, null, null];
        $call = $operationId === null ? null : [
            'operationId' => $operationId,
            'method' => $method,
            'path' => preg_replace_callback('/\{(\w+)\}/', static fn (array $m) => $context[$m[1]] ?? $m[0], $path),
            'body' => $body ?? new \stdClass(),
        ];

        return [
            'state' => $state,
            'causeKey' => "error_state.{$state}.cause",
            'params' => $params === [] ? new \stdClass() : $params,
            'evidence' => array_values($evidence),
            'nextStep' => ['actionId' => $action, 'key' => "error_state.{$state}.next", 'params' => new \stdClass(), 'call' => $call],
        ];
    }

    /** @return list<string> all error states known (the dictionaries must hold a cause and a next step for each) */
    public static function states(): array
    {
        return array_values(array_unique([...array_values(self::STATES), 'unknown']));
    }

    /** @return list<array{source: string, time: string, text: string}> log lines of nexusd as evidence */
    public static function logEvidence(array $lines, int $max = 5): array
    {
        return array_map(
            static fn (array $l) => ['source' => 'service:logs', 'time' => (string) ($l['time'] ?? ''), 'text' => mb_substr(\App\Service\SetupKeys::mask((string) ($l['text'] ?? '')), 0, 300)],
            array_slice($lines, -$max),
        );
    }
}
