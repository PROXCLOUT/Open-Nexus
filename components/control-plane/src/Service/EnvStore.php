<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\EnvironmentVar;
use App\Entity\EnvVar;
use App\Entity\Service;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/** Environment of services: user variables (secrets write-only, stored encrypted) and variables the system manages. */
final readonly class EnvStore
{
    public const KEY_PATTERN = '/^[A-Z_][A-Z0-9_]{0,127}$/';
    /** Names of variables shared by an environment: stricter than a service's own */
    public const ENVIRONMENT_KEY_PATTERN = '/^[A-Z][A-Z0-9_]{0,127}$/';
    /** The system sets these itself (database connections, runtime, process): an environment cannot define them */
    private const RESERVED = ['DATABASE_URL', 'PATH', 'HOME', 'USER', 'SHELL', 'PWD', 'HOSTNAME', 'PORT', 'IFS', 'PHPRC', 'PHP_INI_SCAN_DIR', 'TERM', 'LANG'];
    private const RESERVED_PREFIXES = ['DB_', 'NEXUS_', 'OPENNEXUS_', 'LD_'];

    public function __construct(private EntityManagerInterface $em, private Secrets $secrets, private PublicUrl $publicUrl)
    {
    }

    /** @return list<EnvVar> sorted by key */
    public function list(Service $service): array
    {
        return $this->em->getRepository(EnvVar::class)->findBy(['service' => $service], ['name' => 'ASC']);
    }

    /**
     * Applies `set` (upsert) and `unset`; managed variables cannot be touched.
     *
     * @param list<array{key: string, value: string, secret: bool, assignedTo?: list<string>}> $set
     * @param list<string>                                           $unset
     *
     * @return list<string> changed keys
     *
     * @throws ProblemException 422 validation.failed
     */
    public function patch(Service $service, array $set, array $unset): array
    {
        $existing = [];
        foreach ($this->list($service) as $var) {
            $existing[$var->getName()] = $var;
        }
        $changed = [];
        if (ServiceSpec::hasPlatformEnv($service)) { // PORT, PUBLIC_URL and TRUST_PROXY belong to the platform: a value of the customer would break the address or the TLS handling
            foreach ([...array_column($set, 'key'), ...$unset] as $key) {
                in_array($key, PublicUrl::INJECTED, true) && throw new ProblemException(422, 'env.platform_managed', ['key' => $key]);
            }
        }
        foreach ($set as $item) {
            ($existing[$item['key']] ?? null)?->isManaged() === true && throw ProblemException::invalid('set.'.$item['key'], 'managed by the system');
            $value = $item['secret'] ? $this->secrets->encrypt($item['value']) : $item['value'];
            $assigned = $item['assignedTo'] ?? [];
            if (isset($existing[$item['key']])) {
                $existing[$item['key']]->set($value, $item['secret'], $assigned);
            } else {
                $this->em->persist($existing[$item['key']] = new EnvVar($service, $item['key'], $value, $item['secret'], false, $assigned));
            }
            $changed[] = $item['key'];
        }
        foreach ($unset as $key) {
            if (!isset($existing[$key])) {
                continue;
            }
            $existing[$key]->isManaged() && throw ProblemException::invalid('unset.'.$key, 'managed by the system');
            $this->em->remove($existing[$key]);
            $changed[] = $key;
        }
        $changed === [] || $service->setEnvDirty(true);
        $this->em->flush();

        return array_values(array_unique($changed));
    }

    /** Why a name cannot be used for a shared variable (`null` = fine). */
    public static function reservedReason(string $key): ?string
    {
        if (in_array($key, self::RESERVED, true)) {
            return 'reserved';
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return 'reserved_prefix';
            }
        }

        return null;
    }

    /** @return list<EnvironmentVar> sorted by key */
    public function environmentList(Environment $environment): array
    {
        return $this->em->getRepository(EnvironmentVar::class)->findBy(['environment' => $environment], ['name' => 'ASC']);
    }

    /** @return array<string, string> shared variables with secrets decrypted (secrets without a value are left out) */
    public function environmentPlain(Environment $environment): array
    {
        $env = [];
        foreach ($this->environmentList($environment) as $var) {
            $var->isMissing() || $env[$var->getName()] = $var->isSecret() ? $this->secrets->decrypt($var->getValue()) : $var->getValue();
        }

        return $env;
    }

    /**
     * The keys {@see environmentPatch()} would change, without changing anything (the plan).
     *
     * @param list<array{key: string, value: string, secret: bool}> $set
     * @param list<string>                                          $unset
     *
     * @return list<string>
     */
    public function environmentChanged(Environment $environment, array $set, array $unset): array
    {
        $existing = [];
        foreach ($this->environmentList($environment) as $var) {
            $existing[$var->getName()] = $var;
        }
        $changed = [];
        foreach ($set as $item) {
            $current = $existing[$item['key']] ?? null;
            $same = $current !== null && !$item['secret'] && !$current->isSecret() && !$current->isMissing() && $current->getValue() === $item['value'];
            $same || $changed[] = $item['key'];
        }
        foreach ($unset as $key) {
            isset($existing[$key]) && $changed[] = $key;
        }

        return array_values(array_unique($changed));
    }

    /**
     * Applies `set` (upsert) and `unset` to the shared variables. Services are not touched: the caller lists {@see affected()} and restarts them.
     *
     * @param list<array{key: string, value: string, secret: bool}> $set
     * @param list<string>                                          $unset
     *
     * @return list<string> changed keys (an identical plain value is not a change)
     */
    public function environmentPatch(Environment $environment, array $set, array $unset): array
    {
        $existing = [];
        foreach ($this->environmentList($environment) as $var) {
            $existing[$var->getName()] = $var;
        }
        $changed = [];
        foreach ($set as $item) {
            $current = $existing[$item['key']] ?? null;
            if ($current !== null && !$item['secret'] && !$current->isSecret() && !$current->isMissing() && $current->getValue() === $item['value']) {
                continue;
            }
            $value = $item['secret'] ? $this->secrets->encrypt($item['value']) : $item['value'];
            if ($current !== null) {
                $current->set($value, $item['secret']);
            } else {
                $this->em->persist($existing[$item['key']] = new EnvironmentVar($environment, $item['key'], $value, $item['secret']));
            }
            $changed[] = $item['key'];
        }
        foreach ($unset as $key) {
            if (isset($existing[$key])) {
                $this->em->remove($existing[$key]);
                $changed[] = $key;
            }
        }
        $this->em->flush();

        return array_values(array_unique($changed));
    }

    /**
     * The services that receive a change of these shared keys: every service that runs a workload, is not a compose app (nothing is
     * shared there, N7) and does not override ALL of the keys with its own variable.
     *
     * @param list<string> $keys
     *
     * @return list<Service>
     */
    public function affected(Environment $environment, array $keys): array
    {
        $affected = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment], ['name' => 'ASC']) as $service) {
            if ($service->isDatabase() || $service->isScriptTemplate() || ($service->getSpec()['build'] ?? null) === 'compose') {
                continue;
            }
            $own = array_map(static fn (EnvVar $v) => $v->getName(), $this->list($service));
            array_diff($keys, $own) === [] || $affected[] = $service;
        }

        return $affected;
    }

    /**
     * What a service really gets, with the source of each value: `system` (managed by the platform: database connection, catalog inputs),
     * `service` (its own variable, wins over the environment), `environment` (shared). Secret values are never returned.
     *
     * @return list<array{key: string, value: ?string, secret: bool, source: string, overrides: bool, missing: bool}>
     */
    public function effective(Service $service): array
    {
        $row = static fn (string $key, EnvVar|EnvironmentVar $var, string $source, bool $overrides): array => ['key' => $key, 'value' => $var->isSecret() ? null : $var->getValue(), 'secret' => $var->isSecret(), 'source' => $source, 'overrides' => $overrides, 'missing' => $var->isMissing()];
        $rows = [];
        if (($service->getSpec()['build'] ?? null) !== 'compose' && !$service->isDatabase()) {
            foreach ($this->environmentList($service->getEnvironment()) as $var) {
                $rows[$var->getName()] = $row($var->getName(), $var, 'environment', false);
            }
        }
        foreach ($this->list($service) as $var) {
            $rows[$var->getName()] = $row($var->getName(), $var, $var->isManaged() ? 'system' : 'service', isset($rows[$var->getName()]));
        }
        if (!$service->isDatabase()) {
            foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $service->getEnvironment(), 'kind' => 'database']) as $database) {
                $prefix = 'DB_'.strtoupper(str_replace('-', '_', $database->getName())).'_';
                foreach ($this->list($database) as $var) {
                    $key = $prefix.substr($var->getName(), 3);
                    $rows[$key] = $row($key, $var, 'system', isset($rows[$key]));
                }
            }
        }
        if (ServiceSpec::hasPlatformEnv($service)) { // set by the platform, shown read-only (`source: system`)
            foreach ($this->publicUrl->display($service) as $key => $value) {
                $rows[$key] = ['key' => $key, 'value' => $value, 'secret' => false, 'source' => 'system', 'overrides' => isset($rows[$key]), 'missing' => false];
            }
        }
        ksort($rows);

        return array_values($rows);
    }

    /** Creates or updates a variable the system maintains. */
    public function setManaged(Service $service, string $key, string $value, bool $secret): void
    {
        $stored = $secret ? $this->secrets->encrypt($value) : $value;
        $var = $this->em->getRepository(EnvVar::class)->findOneBy(['service' => $service, 'name' => $key]);
        if ($var === null) {
            $this->em->persist(new EnvVar($service, $key, $stored, $secret, true));
        } else {
            $var->set($stored, $secret);
        }
    }

    /** @return array<string, string> own variables with secrets decrypted (secrets without a value are left out) */
    public function plain(Service $service): array
    {
        $env = [];
        foreach ($this->list($service) as $var) {
            $var->isMissing() || $env[$var->getName()] = $var->isSecret() ? $this->secrets->decrypt($var->getValue()) : $var->getValue();
        }

        return $env;
    }

    /**
     * Like `plain`, for a reader that must leave nothing behind in the unit of work: the rows are detached again. A removal deletes the variables with one DQL
     * statement; rows still managed then point at a service that is being removed and make the flush fail.
     *
     * @return array<string, string>
     */
    public function read(Service $service): array
    {
        $env = [];
        foreach ($this->list($service) as $var) {
            $var->isMissing() || $env[$var->getName()] = $var->isSecret() ? $this->secrets->decrypt($var->getValue()) : $var->getValue();
            $this->em->detach($var);
        }

        return $env;
    }

    /** @return list<string> secrets that have no value yet (after cloning an environment): the service does not start without them */
    public function missing(Service $service): array
    {
        $own = $this->list($service);
        $names = array_map(static fn (EnvVar $v) => $v->getName(), array_filter($own, static fn (EnvVar $v) => $v->isMissing()));
        $overridden = array_map(static fn (EnvVar $v) => $v->getName(), $own);
        if (!$service->isDatabase() && ($service->getSpec()['build'] ?? null) !== 'compose') {
            foreach ($this->environmentList($service->getEnvironment()) as $var) {
                $var->isMissing() && !in_array($var->getName(), $overridden, true) && $names[] = $var->getName();
            }
        }

        return array_values($names);
    }

    /**
     * What nexusd receives with `workload.deploy` / `workload.restart`: the service's own variables plus the connection of
     * every database of the environment as `DB_<NAME>_HOST|PORT|NAME|USER|PASSWORD`. Compose apps get each variable only
     * for the compose services it is assigned to, nested per compose service (N7).
     *
     * @return array<string, mixed>
     */
    public function forDeploy(Service $service): array
    {
        $compose = ($service->getSpec()['build'] ?? null) === 'compose';
        $shared = $compose || $service->isDatabase() ? [] : $this->environmentPlain($service->getEnvironment());
        $env = array_replace($shared, $this->plain($service)); // the service overrides the environment
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $service->getEnvironment(), 'kind' => 'database']) as $database) {
            if ($database->getId() === $service->getId()) {
                continue;
            }
            $prefix = 'DB_'.strtoupper(str_replace('-', '_', $database->getName())).'_';
            foreach ($this->plain($database) as $key => $value) {
                $env[$prefix.substr($key, 3)] = $value; // DB_HOST -> DB_<NAME>_HOST
            }
        }
        if (ServiceSpec::hasPlatformEnv($service)) {
            unset($env['PORT']);

            return array_replace($env, $this->publicUrl->injected($service)); // the platform wins over every other source
        }
        if (($service->getSpec()['build'] ?? null) !== 'compose') {
            return $env;
        }
        $nested = [];
        foreach ($this->list($service) as $var) {
            foreach ($var->getAssignedTo() as $composeService) {
                isset($env[$var->getName()]) && $nested[$composeService][$var->getName()] = $env[$var->getName()];
            }
        }

        return $nested;
    }

    /** Variable name of a catalog input that holds a secret */
    public static function catalogKey(string $input): string
    {
        return 'CATALOG_'.strtoupper(preg_replace('/([a-z])([A-Z])/', '$1_$2', $input));
    }
}
