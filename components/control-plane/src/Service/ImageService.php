<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Isolation;
use App\Entity\Service;
use App\Plan\Limits;
use App\Store\Image\ImageRegistries;
use App\Store\Image\ImageSpec;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Container services from store templates of source `image` (ADR-0028): the spec a service carries, the checks before anything is created
 * (tier, registry allowlist again, quota), the plan the customer confirms, and what `workload.deploy` receives.
 *
 * Phase 1: only a curated template can start one; the customer never types an image (`ServiceSpec` answers `403 image.operator_only`).
 */
final readonly class ImageService
{
    public function __construct(private EntityManagerInterface $em, private ImageRegistries $registries)
    {
    }

    /**
     * The spec of an image service from the (already validated) source of its template: everything but the type; env stays a mapping
     * (names to input or default), the values are resolved at deploy time so that secrets never land in the spec.
     *
     * @param array<string, mixed> $source
     * @param array{plain: array<string, mixed>, secret: array<string, string>} $inputs
     *
     * @return array<string, mixed>
     */
    public static function specOf(array $source, array $inputs): array
    {
        self::resolveEnv($source['env'] ?? [], $inputs['plain'], $inputs['secret']); // refuses a value nexusd would refuse, before anything is created

        return array_diff_key($source, ['type' => 1]);
    }

    /**
     * The environment of the instance: only what the template maps (no platform variables, no shared environment variables of the customer).
     *
     * @param array<string, array{input?: string, default?: string}> $map
     * @param array<string, mixed>                                   $plain  plain inputs
     * @param array<string, string>                                  $secret secret inputs
     *
     * @return array<string, string>
     */
    public static function resolveEnv(array $map, array $plain, array $secret): array
    {
        $env = [];
        foreach ($map as $name => $def) {
            $value = isset($def['input']) ? ($plain[$def['input']] ?? $secret[$def['input']] ?? null) : null;
            $value ??= $def['default'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $value = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            ImageSpec::envValue($value) || throw ProblemException::invalid('inputs.'.($def['input'] ?? $name), 'text up to 4096 characters without NUL, CR or LF');
            $env[(string) $name] = $value;
        }

        return $env;
    }

    /**
     * Everything that must hold before the customer may confirm: no VM tier, registry still allowed, digest present, and the sum of cell, services and volumes
     * within the plan. Returns the steps of the plan.
     *
     * @param array<string, mixed> $spec the `image` part of the service spec
     *
     * @return list<array{string, array<string, scalar|null>}>
     *
     * @throws ProblemException 409 container.runtime_unsupported_tier|limit.exceeded, 422 image.registry_forbidden|platform.image_unpinned
     */
    public function check(Environment $environment, array $spec): array
    {
        $environment->getProject()->getIsolation() === Isolation::Standard || throw ProblemException::conflict('container.runtime_unsupported_tier');
        $source = ImageSpec::parse(['type' => 'image'] + $spec, $this->registries); // the allowlist again: it may have changed since the template was published
        $need = ImageSpec::footprint($source);
        $quota = $this->quota($environment, $need);
        foreach (['cpu', 'memoryMB', 'diskGB'] as $resource) {
            $quota[$resource]['total'] > $quota[$resource]['max'] && throw ProblemException::conflict('limit.exceeded', ['limit' => $resource, 'max' => $quota[$resource]['max'], 'need' => $quota[$resource]['total']]);
        }

        return $this->plan($source, $quota);
    }

    /**
     * What the environment uses against its plan, with the new service on top: the cell, every other image service (limits and disk with volumes).
     *
     * @param array{cpu: float, memoryMB: int, diskGB: int} $add
     *
     * @return array<string, array{cell: float|int, services: float|int, add: float|int, total: float|int, max: float|int}>
     */
    public function quota(Environment $environment, array $add, ?Service $except = null): array
    {
        $cell = $environment->cellLimits();
        $max = Limits::cell($environment->getProject()->effectiveLimits());
        $services = ['cpu' => 0.0, 'memoryMB' => 0, 'diskGB' => 0];
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment]) as $other) {
            if ($other->isImageService() && $other->getStatus() !== 'deleting' && $other->getId() !== $except?->getId()) {
                foreach (ImageSpec::footprint(['type' => 'image'] + $other->getSpec()['image']) as $key => $value) {
                    $services[$key] += $value;
                }
            }
        }
        $out = [];
        foreach (['cpu', 'memoryMB', 'diskGB'] as $key) {
            $out[$key] = ['cell' => $cell[$key], 'services' => $services[$key], 'add' => $add[$key], 'total' => $cell[$key] + $services[$key] + $add[$key], 'max' => $max[$key]];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>                $source
     * @param array<string, array<string, mixed>> $quota
     *
     * @return list<array{string, array<string, scalar|null>}>
     */
    private function plan(array $source, array $quota): array
    {
        $image = $source['image'];
        $steps = [['plan.image_install', ['image' => $image['name'], 'tag' => $image['tag'] ?? '', 'digest' => substr($image['digest'], 0, 19)]]];
        ($image['trust'] ?? 'community') === 'community' && $steps[] = ['plan.image_community', ['image' => $image['name']]];
        $steps[] = ['plan.image_limits', ['cpu' => $source['resources']['cpu'], 'memoryMB' => $source['resources']['memoryMB'], 'diskGB' => $source['resources']['diskGB']]];
        foreach ($source['volumes'] as $volume) {
            $steps[] = ['plan.image_volume', ['name' => $volume['name'], 'path' => $volume['path'], 'sizeGB' => $volume['sizeGB']]];
        }
        $steps[] = ['plan.image_quota', [
            'cpu' => $quota['cpu']['total'], 'cpuMax' => $quota['cpu']['max'], 'memoryMB' => $quota['memoryMB']['total'], 'memoryMax' => $quota['memoryMB']['max'],
            'diskGB' => $quota['diskGB']['total'], 'diskMax' => $quota['diskGB']['max'],
        ]];
        foreach (self::publicPorts($source) as $port) {
            $steps[] = ['plan.image_public_port', ['name' => $port['name'], 'protocol' => $port['protocol'], 'port' => $port['targetPort']]];
        }
        $source['network']['egress'] === [] || $steps[] = ['plan.image_egress', ['hosts' => implode(', ', $source['network']['egress'])]];
        ImageSpec::routePort($source) === null || $steps[] = ['plan.image_panel_route', []];
        $source['tlsInsecureInternal'] && $steps[] = ['plan.image_tls_internal', []];

        return $steps;
    }

    /**
     * The public ports of a template as `ServicePorts::requestAll` takes them (one entry per number; a range is expanded). Requested within the limits
     * of the subscription, never forced, never a reason to fail the install.
     *
     * @param array<string, mixed> $source
     *
     * @return list<array{name: string, protocol: string, targetPort: int, preferredPublicPort?: int}>
     */
    public static function publicPorts(array $source): array
    {
        $out = [];
        foreach ($source['ports'] as $port) {
            if (!$port['public']) {
                continue;
            }
            $targets = isset($port['containerPort']) ? [$port['containerPort']] : range($port['containerPortFrom'], $port['containerPortTo']);
            $publics = isset($port['publicPort']) ? [$port['publicPort']] : (isset($port['publicPortFrom']) ? range($port['publicPortFrom'], $port['publicPortTo']) : []);
            foreach ($targets as $i => $target) {
                $out[] = ['name' => count($targets) === 1 ? $port['name'] : $port['name'].'-'.$target, 'protocol' => $port['proto'], 'targetPort' => $target] + (isset($publics[$i]) ? ['preferredPublicPort' => $publics[$i]] : []);
            }
        }

        return $out;
    }

    /**
     * What `workload.deploy` receives besides the common fields (nexusd-ops.md, "Container-Dienste"): `tlsInsecureInternal` is a property of the service,
     * set here from the template and never by a caller of `route.set`.
     *
     * @param array<string, mixed>  $spec the `image` part of the service spec
     * @param array<string, string> $env  {@see self::resolveEnv()}
     *
     * @return array<string, mixed>
     */
    public static function payload(array $spec, array $env, string $label): array
    {
        $upstream = null;
        $ports = array_map(static function (array $p) use (&$upstream): array {
            isset($p['upstream']) && $upstream = $p['upstream'];

            return array_diff_key($p, ['upstream' => 1]);
        }, $spec['ports']);
        $check = $spec['healthCheck'] ?? null;

        return [
            'kind' => 'app', 'runtime' => 'image', 'label' => $label,
            'image' => ['name' => $spec['image']['name'], 'tag' => $spec['image']['tag'] ?? 'latest', 'digest' => $spec['image']['digest']],
            'port' => ImageSpec::routePort(['ports' => $spec['ports']]),
            'ports' => $ports, 'volumes' => $spec['volumes'],
            'limits' => ['cpu' => $spec['resources']['cpu'], 'memoryMB' => $spec['resources']['memoryMB'], 'diskGB' => $spec['resources']['diskGB']],
            'egress' => $spec['network']['egress'], 'env' => (object) $env, 'exclusiveVolume' => true, 'policyExceptions' => [],
            'tlsInsecureInternal' => $spec['tlsInsecureInternal'], 'runAsNonRoot' => $spec['runAsNonRoot'],
        ] + ($upstream === null ? [] : ['upstream' => ['scheme' => $upstream]])
          + ['healthCheck' => $check === null ? null : (isset($check['tcp']) ? ['tcp' => $check['tcp']] : ['path' => $check['path'], 'expectedStatus' => 0, 'timeoutSeconds' => 5, 'observeSeconds' => 60])];
    }
}
