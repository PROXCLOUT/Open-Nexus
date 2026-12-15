<?php

declare(strict_types=1);

namespace App\Store;

use App\Store\Stack\StackSpec;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\Cells;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs the scripts of a local Store entry (ADR-0018) in the target cell through the nexusd ops `store.script.start|status` (detached run, polled: `StoreScriptRuns`), and handles the
 * inputs of the entry. The script text goes only to the cell of the installation's environment (never another cell); inputs of type
 * `password` are stored encrypted and travel only as environment values, are redacted from the output and never reach a log, the
 * job payload or the audit trail.
 */
final readonly class StoreScripts
{
    public const MAX_OUTPUT = 65536;

    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private Secrets $secrets,
        private LocalStore $local,
        private Events $events,
        private Audit $audit,
        private JobLog $log,
        private StoreScriptRuns $runs,
    ) {
    }

    // ───────── inputs ─────────

    /**
     * Validates the values the customer entered against the inputs of the version.
     *
     * @param list<array<string, mixed>>   $spec     `StoreItemInputField`s of the version
     * @param array<string, mixed>         $given    key => value from the request
     * @param array<string, array{v: string, s: bool}> $existing stored values (update: kept when not given again)
     *
     * @return array<string, array{v: string, s: bool}> plain values, `s` marks secrets (not yet encrypted)
     */
    public function resolveInputs(array $spec, array $given, array $existing = []): array
    {
        $known = array_column($spec, 'key');
        foreach (array_keys($given) as $key) {
            in_array($key, $known, true) || throw ProblemException::invalid('inputs.'.$key, 'a known input');
        }
        $out = [];
        foreach ($spec as $field) {
            $key = $field['key'];
            $secret = $field['type'] === 'password';
            if (($field['hidden'] ?? false) === true) { // preset by the operator: the stored default always wins, a client-sent value is ignored
                ($field['default'] ?? null) !== null && $out[$key] = ['v' => $this->coerce($field, $field['default']), 's' => $secret];
            } elseif (array_key_exists($key, $given) && $given[$key] !== null && $given[$key] !== '') {
                $out[$key] = ['v' => $this->coerce($field, $given[$key]), 's' => $secret];
            } elseif (isset($existing[$key])) {
                $out[$key] = ['v' => $secret ? $this->secrets->decrypt($existing[$key]['v']) : $existing[$key]['v'], 's' => $secret];
            } elseif (($field['default'] ?? null) !== null) {
                $out[$key] = ['v' => $this->coerce($field, $field['default']), 's' => $secret];
            } elseif ($field['required']) {
                throw new ProblemException(422, 'extension.input_missing', ['key' => $key]);
            }
        }

        return $out;
    }

    /** @param array<string, array{v: string, s: bool}> $plain @return array<string, array{v: string, s: bool}> secrets encrypted for the database */
    public function seal(array $plain): array
    {
        return array_map(fn (array $i) => ['v' => $i['s'] ? $this->secrets->encrypt($i['v']) : $i['v'], 's' => $i['s']], $plain);
    }

    /** @param array<string, mixed> $field */
    private function coerce(array $field, mixed $value): string
    {
        $key = 'inputs.'.$field['key'];
        $value = match ($field['type']) {
            'bool' => is_bool($value) ? ($value ? 'true' : 'false') : (in_array($value, ['true', 'false'], true) ? $value : throw ProblemException::invalid($key, 'true or false')),
            'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (string) $value : throw ProblemException::invalid($key, 'a number'),
            'select' => is_string($value) && in_array($value, $field['options'] ?? [], true) ? $value : throw ProblemException::invalid($key, 'one of the options'),
            default => is_scalar($value) ? (string) $value : throw ProblemException::invalid($key, 'text'),
        };
        strlen($value) <= 2000 && !str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8') || throw ProblemException::invalid($key, 'text up to 2000 characters');

        return $value;
    }

    /** Plain inputs for a job payload (test run): encrypted as a whole, so that passwords never sit in the database in the clear. @param array<string, array{v: string, s: bool}> $plain */
    public function pack(array $plain): string
    {
        return $this->secrets->encrypt(json_encode($plain, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{v: string, s: bool}> */
    public function unpack(string $packed): array
    {
        return json_decode($this->secrets->decrypt($packed), true, 8, JSON_THROW_ON_ERROR);
    }

    // ───────── running ─────────

    /**
     * Runs the script of a phase of the installation's pinned (or the given) version in the cell of its environment.
     *
     * @return array{phase: string, exitCode: int, stdout: string, stderr: string, truncated: bool, timedOut: bool, durationMs: int}|null null: the version has no script for the phase
     *
     * @throws \App\Nexusd\NexusdException
     * @throws JobFailure
     */
    public function run(ExtensionInstallation $installation, string $phase, string $version, Job $job): ?array
    {
        $versionRow = $this->local->version($installation->getStoreItemId(), $version);
        $content = $versionRow->getContent();
        $script = $content['scripts'][$phase] ?? null;
        if ($script === null) {
            return null;
        }
        $environmentId = $installation->getEnvironmentId() ?? throw new JobFailure('extension.environment_required');
        $environment = $this->em->find(Environment::class, $environmentId);
        $environment !== null && $environment->projectId() === $installation->projectId() && $environment->isActive() || throw new JobFailure('environment.not_ready', retryable: true);
        $resource = $installation->getServiceId() === null ? $environment : ($this->em->find(Service::class, $installation->getServiceId()) ?? $environment);

        [$env, $secretKeys, $secretValues] = $this->environment($content['inputs'], $installation->getInputs());
        $args = ($resource instanceof Service ? [] : ['service' => null]) + [
            'itemId' => $installation->getStoreItemId(), 'version' => $version, 'phase' => $phase, 'script' => $script, 'scriptSha256' => hash('sha256', $script),
            'env' => $env === [] ? new \stdClass() : $env, 'secretKeys' => $secretKeys, 'timeoutSeconds' => (int) $content['timeoutSeconds'],
        ];
        $result = $this->log->step($job, 'script_'.$phase, 'store.script.run', $installation->getStoreItemId().' '.$version.' · timeout '.(int) $content['timeoutSeconds'].' s', fn () => $this->runs->execute($job, 'script:'.$phase, $args, $this->runs->via($resource)), $secretValues, fn (array $r) => $this->outcome($phase, $r, $secretValues));

        $run = $this->outcome($phase, $result, $secretValues);
        $installation->recordScript($phase, $run['exitCode']);
        $this->audit->recordIds(
            $job->getActor(), 'store.script.run', $installation->getStoreItemId(),
            ['version' => $version, 'phase' => $phase, 'environment' => $environment->getId(), 'scriptSha256' => hash('sha256', $script), 'exitCode' => $run['exitCode'], 'durationMs' => $run['durationMs']],
            $installation->customerId(), $installation->subscriptionId(), $installation->projectId(),
        );
        if ($run['exitCode'] !== 0) {
            $this->audit->recordIds($job->getActor(), 'store.script.run_failed', $installation->getStoreItemId(), ['version' => $version, 'phase' => $phase, 'exitCode' => $run['exitCode']], $installation->customerId(), $installation->subscriptionId(), $installation->projectId());
            $this->events->publish(
                'store.script.run_failed',
                ['item' => $installation->getName(), 'version' => $version, 'phase' => $phase, 'project' => $installation->getProject()->getName(), 'exitCode' => $run['exitCode']],
                ['customerId' => $installation->customerId(), 'subscriptionId' => (string) $installation->subscriptionId(), 'projectId' => $installation->projectId(), 'extensionId' => $installation->getId()],
                'store.script.run_failed:'.$job->getId().':'.$phase,
            );
        }

        return $run;
    }

    /**
     * Runs a script of a version in a given cell with plain input values (test run). The cell must belong to `$environment`'s node.
     *
     * @param array<string, array{v: string, s: bool}>                                                  $inputs plain values
     * @param array{env: array<string, string>, secretKeys: list<string>, secretValues: list<string>}|null $linked values a stack adds (connection string, secret)
     *
     * @return array{phase: string, exitCode: int, stdout: string, stderr: string, truncated: bool, timedOut: bool, durationMs: int}|null
     */
    public function runIn(Environment $environment, string $cell, string $itemId, string $version, string $phase, array $content, array $inputs, Job $job, ?array $linked = null): ?array
    {
        $script = $content['scripts'][$phase] ?? null;
        if ($script === null) {
            return null;
        }
        $env = [];
        $secretKeys = [];
        $secretValues = [];
        foreach ($content['inputs'] as $field) {
            if (isset($inputs[$field['key']])) {
                $env[$field['key']] = $inputs[$field['key']]['v'];
                if ($field['type'] === 'password') {
                    $secretKeys[] = $field['key'];
                    $secretValues[] = $inputs[$field['key']]['v'];
                }
            }
        }
        $env = ($linked['env'] ?? []) + $env;
        $secretKeys = [...$secretKeys, ...($linked['secretKeys'] ?? [])];
        $secretValues = [...$secretValues, ...($linked['secretValues'] ?? [])];
        $args = [
            'service' => null, 'itemId' => $itemId, 'version' => $version, 'phase' => $phase, 'script' => $script, 'scriptSha256' => hash('sha256', $script),
            'env' => $env === [] ? new \stdClass() : $env, 'secretKeys' => $secretKeys, 'timeoutSeconds' => (int) $content['timeoutSeconds'],
        ] + self::prepareArgs($content, $phase);
        $result = $this->log->step($job, 'script_'.$phase, 'store.script.run', $itemId.' '.$version.' · timeout '.(int) $content['timeoutSeconds'].' s', fn () => $this->runs->execute($job, 'testscript:'.$phase, $args, $this->runs->viaCell($environment, $cell)), $secretValues, fn (array $r) => $this->outcome($phase, $r, $secretValues));

        return $this->outcome($phase, $result, $secretValues);
    }

    /**
     * Runs one phase of a version in the cell of a template service (update, healthcheck, uninstall) with values that are already resolved. The script
     * goes to the cell of the service's environment only; secret values are redacted from the output and never reach the log, the audit trail or an
     * event. The run is audited (`store.script.run`, `store.script.run_failed`) like the one of an installation.
     *
     * @param array<string, mixed> $content      content of the version
     * @param array<string, string> $env
     * @param list<string>         $secretKeys
     * @param list<string>         $secretValues
     *
     * @return array{phase: string, exitCode: int, stdout: string, stderr: string, truncated: bool, timedOut: bool, durationMs: int}|null null: the version has no script for the phase
     *
     * @throws \App\Nexusd\NexusdException
     */
    public function runForService(Service $service, string $version, string $phase, array $content, array $env, array $secretKeys, array $secretValues, Job $job): ?array
    {
        $script = $content['scripts'][$phase] ?? null;
        if ($script === null) {
            return null;
        }
        $itemId = (string) ($service->getSpec()['catalogId'] ?? '');
        $args = [
            'service' => null, 'itemId' => $itemId, 'version' => $version, 'phase' => $phase, 'script' => $script, 'scriptSha256' => hash('sha256', $script),
            'env' => $env === [] ? new \stdClass() : $env, 'secretKeys' => $secretKeys, 'timeoutSeconds' => (int) $content['timeoutSeconds'],
        ] + self::prepareArgs($content, $phase);
        $result = $this->log->step($job, 'script_'.$phase, 'store.script.run', $itemId.' '.$version.' · timeout '.(int) $content['timeoutSeconds'].' s', fn () => $this->runs->execute($job, 'script:'.$phase, $args, $this->runs->via($service->getEnvironment())), $secretValues, fn (array $r) => $this->outcome($phase, $r, $secretValues));
        $run = $this->outcome($phase, $result, $secretValues);
        $this->audit->recordIds(
            $job->getActor(), 'store.script.run', $itemId,
            ['version' => $version, 'phase' => $phase, 'environment' => $service->getEnvironment()->getId(), 'service' => $service->getId(), 'scriptSha256' => hash('sha256', $script), 'exitCode' => $run['exitCode'], 'durationMs' => $run['durationMs']],
            $service->customerId(), $service->subscriptionId(), $service->projectId(),
        );
        if ($run['exitCode'] !== 0) {
            $this->audit->recordIds($job->getActor(), 'store.script.run_failed', $itemId, ['version' => $version, 'phase' => $phase, 'exitCode' => $run['exitCode'], 'service' => $service->getId()], $service->customerId(), $service->subscriptionId(), $service->projectId());
            $this->events->publish(
                'store.script.run_failed',
                ['item' => $service->getName(), 'version' => $version, 'phase' => $phase, 'project' => $service->getEnvironment()->getProject()->getName(), 'exitCode' => $run['exitCode']],
                ['customerId' => $service->customerId(), 'subscriptionId' => (string) $service->subscriptionId(), 'projectId' => $service->projectId(), 'serviceId' => $service->getId()],
                'store.script.run_failed:'.$job->getId().':'.$phase,
            );
        }

        return $run;
    }

    /**
     * What nexusd prepares in the cell before an install or update script (Node.js, allowlisted Debian packages of the stack), as the `prepare` argument.
     *
     * @param array<string, mixed> $content content of the version
     *
     * @return array{prepare?: array<string, mixed>}
     */
    private static function prepareArgs(array $content, string $phase): array
    {
        $prepare = in_array($phase, ['install', 'update'], true) ? StackSpec::prepare($content['stack'] ?? null) : null;

        return $prepare === null ? [] : ['prepare' => $prepare];
    }

    /**
     * @param list<array<string, mixed>>                $spec
     * @param array<string, array{v: string, s: bool}> $stored
     *
     * @return array{0: array<string, string>, 1: list<string>, 2: list<string>} env, secret keys, secret values
     */
    private function environment(array $spec, array $stored): array
    {
        $env = [];
        $keys = [];
        $values = [];
        foreach ($spec as $field) {
            $row = $stored[$field['key']] ?? null;
            if ($row === null) {
                continue;
            }
            $value = $row['s'] ? $this->secrets->decrypt($row['v']) : $row['v'];
            $env[$field['key']] = $value;
            if ($field['type'] === 'password') {
                $keys[] = $field['key'];
                $values[] = $value;
            }
        }

        return [$env, $keys, $values];
    }

    /**
     * @param array<string, mixed> $result       answer of nexusd
     * @param list<string>         $secretValues redacted again here: whatever nexusd missed must not be stored
     */
    private function outcome(string $phase, array $result, array $secretValues): array
    {
        $clean = static function (mixed $text) use ($secretValues): string {
            $text = (string) $text;
            foreach ($secretValues as $secret) {
                strlen($secret) >= 3 && $text = str_replace($secret, '***', $text);
            }

            return strlen($text) > self::MAX_OUTPUT ? mb_strcut($text, strlen($text) - self::MAX_OUTPUT) : $text;
        };

        return [
            'phase' => $phase, 'exitCode' => (int) ($result['exitCode'] ?? 1), 'stdout' => $clean($result['stdout'] ?? ''), 'stderr' => $clean($result['stderr'] ?? ''),
            'truncated' => (bool) ($result['truncated'] ?? false), 'timedOut' => (bool) ($result['timedOut'] ?? false), 'durationMs' => (int) ($result['durationMs'] ?? 0),
        ];
    }
}
