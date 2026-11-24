<?php

declare(strict_types=1);

namespace App\Hosting\Php;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Service;
use App\Hosting\Runtime\RuntimeCatalog;
use App\Hosting\Runtime\RuntimeSpecs;

/** What a change of PHP settings must satisfy beyond syntax: enabled versions, locks of the plan, the resource limits of the cell. */
final readonly class PhpPolicy
{
    /** A PHP worker needs about this much memory; `fpm.maxChildren` is capped by the memory of the cell */
    public const MB_PER_WORKER = 64;

    public function __construct(private PhpStore $store)
    {
    }

    /**
     * @param array<string, mixed> $old normalized settings in force
     * @param array<string, mixed> $new normalized settings requested
     *
     * @return list<string> the ids that change
     *
     * @throws ProblemException 422 php.version_disabled | php.directive_locked | php.fpm_exceeds_limits
     */
    public function assertChange(Service $service, array $old, array $new, bool $operator): array
    {
        $changed = PhpDirectives::changed($old, $new);
        if (in_array('version', $changed, true)) {
            $this->store->isEnabled($new['version']) || throw new ProblemException(422, 'php.version_disabled', ['version' => $new['version']]);
        }
        if (!$operator) {
            $locked = array_column($this->store->plan($service->getSubscription()->getPlan()->getId())['locked'], 'reason', 'key');
            foreach ($changed as $id) {
                $key = isset($locked[$id]) ? $id : (str_starts_with($id, 'advanced.') && isset($locked['advanced']) ? 'advanced' : null);
                $key === null || throw new ProblemException(422, 'php.directive_locked', ['directive' => $id, 'reason' => $locked[$key]]);
            }
        }
        if (in_array('fpm', $changed, true)) {
            $memory = $service->getEnvironment()->cellLimits()['memoryMB'];
            $allowed = max(1, intdiv($memory, self::MB_PER_WORKER));
            $new['fpm']['maxChildren'] <= $allowed || throw new ProblemException(422, 'php.fpm_exceeds_limits', ['maxChildren' => $new['fpm']['maxChildren'], 'allowed' => $allowed, 'memoryMB' => $memory]);
        }

        return $changed;
    }

    /** A version a customer may newly choose for a service (create or change): enabled by the operator and in support. */
    public function assertSelectable(string $version): void
    {
        $this->store->isEnabled($version) || throw new ProblemException(422, 'php.version_disabled', ['version' => $version]);
        RuntimeCatalog::isEol('php', $version) && throw new ProblemException(422, 'runtime.version_eol', ['version' => $version]);
    }

    /**
     * A new PHP website without a chosen version gets the default of the plan; a chosen one must be enabled by the operator.
     *
     * @param array{kind: string, spec: array<string, mixed>, secrets: array<string, string>} $parsed
     * @param array<string, mixed>                                                            $website the `website` object of the request
     *
     * @return array{kind: string, spec: array<string, mixed>, secrets: array<string, string>}
     */
    public function onCreate(Environment $environment, array $parsed, array $website): array
    {
        if ($parsed['kind'] !== 'website' || !isset($parsed['spec']['php'])) {
            return $parsed;
        }
        $raw = is_array($website['php'] ?? null) ? $website['php'] : [];
        isset($raw['version']) || $raw['version'] = $this->store->defaultVersion($environment->getSubscription()->getPlan()->getId());
        $this->assertSelectable((string) $raw['version']);
        $parsed['spec']['php'] = RuntimeSpecs::php($raw, $parsed['spec']['runtime']);

        return $parsed;
    }

    /** @return list<string> the base list of the operator plus the service's own: what `disable_functions` really is */
    public function effectiveDisabledFunctions(array $php): array
    {
        $all = array_values(array_unique([...$this->store->get()['baseDisabledFunctions'], ...$php['disableFunctions']]));
        sort($all);

        return $all;
    }

    /** @return list<array{key: string, reason: string}> locks of the plan of this service */
    public function locks(Service $service): array
    {
        return $this->store->plan($service->getSubscription()->getPlan()->getId())['locked'];
    }
}
