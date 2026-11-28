<?php

declare(strict_types=1);

namespace App\Store;

use App\Entity\Service;
use App\Security\Secrets;
use App\Service\EnvStore;
use App\Store\Stack\StackEnv;

/**
 * The values a script of an installed template service (update, healthcheck, uninstall) runs with: what was entered at the install (plain values
 * from the service, secrets from the encrypted managed variables), what the update dialog adds (values typed for this run only, never stored),
 * the hidden inputs from the defaults of the version, and the values of the stack (connection string, address). One place, so that update and
 * uninstall hand the script the same shape as the install did (`DeployRunner::deployScriptTemplate`).
 */
final readonly class TemplateRuns
{
    public function __construct(private StoreScripts $scripts, private EnvStore $env, private StackEnv $stack, private Secrets $secrets)
    {
    }

    /**
     * Resolves the inputs of a version: typed-in values win, then what the service holds, then the defaults; hidden inputs always take the default of
     * the version (a client cannot change them).
     *
     * @param list<array<string, mixed>> $inputs `inputs` of the version content
     * @param array<string, mixed>       $given  values of this request (key => value)
     *
     * @return array<string, array{v: string, s: bool}> plain
     *
     * @throws \App\Api\ProblemException 422 extension.input_missing|validation.failed
     */
    public function resolve(Service $service, array $inputs, array $given): array
    {
        $stored = $this->stored($service, $inputs);
        $existing = [];
        foreach ($stored as $key => $row) {
            $existing[$key] = $row['s'] ? ['v' => $this->secrets->encrypt($row['v']), 's' => true] : $row;
        }

        return $this->scripts->resolveInputs($inputs, $given, $existing);
    }

    /**
     * @param list<array<string, mixed>>                $inputs   `inputs` of the version content
     * @param array<string, array{v: string, s: bool}>  $resolved
     *
     * @return array{env: array<string, string>, secretKeys: list<string>, secretValues: list<string>}
     */
    public function environment(Service $service, array $content, array $resolved): array
    {
        $env = [];
        $secretKeys = [];
        $secretValues = [];
        foreach ($content['inputs'] as $field) {
            $key = $field['key'];
            if (!isset($resolved[$key])) {
                continue;
            }
            $value = $resolved[$key]['v'];
            $env[$key] = $field['type'] === 'bool' ? ($value === 'true' || $value === '1' ? '1' : '0') : $value; // like the install: 1/0
            if ($field['type'] === 'password') {
                $secretKeys[] = $key;
                $secretValues[] = $value;
            }
        }
        $linked = $this->stack->resolve($service, $content['stack'] ?? null, $env);

        return ['env' => $linked['env'] + $env, 'secretKeys' => [...$secretKeys, ...$linked['secretKeys']], 'secretValues' => [...$secretValues, ...$linked['secretValues']]];
    }

    /**
     * What the service holds of the inputs of a version.
     *
     * @param list<array<string, mixed>> $inputs
     *
     * @return array<string, array{v: string, s: bool}>
     */
    private function stored(Service $service, array $inputs): array
    {
        $plain = $service->getSpec()['inputs'] ?? [];
        $managed = $this->env->read($service);
        $out = [];
        foreach ($inputs as $field) {
            $key = $field['key'];
            if ($field['type'] === 'password') {
                isset($managed[EnvStore::catalogKey($key)]) && $out[$key] = ['v' => (string) $managed[EnvStore::catalogKey($key)], 's' => true];
            } elseif (isset($plain[$key])) {
                $out[$key] = ['v' => is_bool($plain[$key]) ? ($plain[$key] ? 'true' : 'false') : (string) $plain[$key], 's' => false];
            }
        }

        return $out;
    }

    /** The inputs a person has to type again for the update of a service: secrets and new required inputs. @param list<array<string, mixed>> $inputs @return list<array<string, mixed>> */
    public function askFor(Service $service, array $inputs): array
    {
        $stored = $this->stored($service, $inputs);
        $ask = [];
        foreach ($inputs as $field) {
            if (($field['hidden'] ?? false) === true) {
                continue;
            }
            $has = isset($stored[$field['key']]);
            $secret = $field['type'] === 'password';
            if ($secret || (!$has && $field['required'] && ($field['default'] ?? null) === null)) {
                $ask[] = [
                    'key' => $field['key'], 'type' => $field['type'] === 'password' ? 'secret' : $field['type'], 'label' => $field['label'], 'hint' => $field['hint'] ?? null, 'help' => $field['help'] ?? null,
                    'example' => $field['example'] ?? null, 'required' => $field['required'] && !$has, 'stored' => $has,
                ] + (($field['links'] ?? []) === [] ? [] : ['links' => $field['links']]);
            }
        }

        return $ask;
    }
}
