<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Service;
use App\Entity\User;
use App\Hosting\Ingress\IngressSettings;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Project\Environments;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Web server settings and maintenance mode of a service: plan, then confirm; the jobs `service.web_settings` / `service.maintenance`
 * replace the edge routes of the service's domains (`route.set` with `options` / `page`), no restart and no new deployment.
 */
final class WebSettingsController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly Cells $cells,
        private readonly JobQueue $jobs,
        private readonly IngressSettings $ingress,
    ) {
    }

    #[Op('GET', '/services/{serviceId}/web-settings', 'getServiceWebSettings', 'service.read')]
    public function show(string $serviceId): JsonResponse
    {
        $service = $this->routable($this->access->load(Service::class, $serviceId));

        return $this->json(WebSettings::view($service->getSpec(), $this->ipRules()));
    }

    #[Op('PUT', '/services/{serviceId}/web-settings', 'updateServiceWebSettings', 'service.manage')]
    public function update(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->routable($this->access->load(Service::class, $serviceId));
        Environments::assertUsable($service->getEnvironment());
        $body = Body::from($request);
        $current = WebSettings::stored($service->getSpec());
        $new = WebSettings::parse($body, $current, $service->getKind() === 'website', $this->ipRules());
        $changed = WebSettings::changed($current, $new);
        $changed === [] && throw ProblemException::conflict('web_settings.no_change');

        if (!$body->confirmed()) {
            $warnings = [];
            if ($service->getKind() === 'website') {
                foreach ($new['errorPages'] as $code => $path) {
                    if ($path !== null && $new['errorPages'][$code] !== $current['errorPages'][$code] && !$this->exists($service, $path)) {
                        $warnings[] = ['key' => 'web_settings.warning.error_page_missing', 'params' => (object) ['code' => (string) $code, 'path' => 'www/'.$this->root($service).$path]];
                    }
                }
            }

            $steps = [['plan.web_settings_apply', ['name' => $service->getName(), 'groups' => implode(', ', $changed)]], 'plan.web_settings_no_restart'];
            foreach ($warnings as $w) {
                $steps[] = [$w['key'], (array) $w['params']];
            }

            return $this->json((new Plan('service.web_settings', $steps))->toArray() + ['changed' => $changed, 'warnings' => $warnings]);
        }

        return $this->accepted($this->jobs->enqueue('service.web_settings', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['serviceId' => $service->getId(), 'web' => $new], $service, ['type' => 'service', 'id' => $service->getId()]));
    }

    #[Op('PUT', '/services/{serviceId}/maintenance', 'setServiceMaintenance', 'service.manage')]
    public function maintenance(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->routable($this->access->load(Service::class, $serviceId));
        Environments::assertUsable($service->getEnvironment());
        $body = Body::from($request);
        array_diff(array_keys($body->all()), ['enabled', 'confirm']) === [] || throw ProblemException::invalid((string) array_values(array_diff(array_keys($body->all()), ['enabled', 'confirm']))[0], 'unknown field');
        $enabled = $body->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'boolean');
        $enabled === (($service->getSpec()['maintenance'] ?? false) === true) && throw ProblemException::conflict('maintenance.no_change');

        if (!$body->confirmed()) {
            return $this->json((new Plan('service.maintenance', [[$enabled ? 'plan.maintenance_on' : 'plan.maintenance_off', ['name' => $service->getName()]]]))->toArray() + ['enabled' => $enabled]);
        }

        return $this->accepted($this->jobs->enqueue('service.maintenance', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['serviceId' => $service->getId(), 'enabled' => $enabled], $service, ['type' => 'service', 'id' => $service->getId()]));
    }

    /** Websites, apps and catalog services are routed by the edge; databases and local store templates are not. */
    private function routable(Service $service): Service
    {
        ($service->isDatabase() || $service->isScriptTemplate()) && throw ProblemException::conflict('service.kind_invalid');

        return $service;
    }

    /** Behind the Cloudflare tunnel every connection comes from `cloudflared`: address lists would act on the wrong address. */
    private function ipRules(): bool
    {
        return $this->ingress->mode() !== 'tunnel';
    }

    private function root(Service $service): string
    {
        $root = DocumentRoot::stored($service->getSpec()['documentRoot'] ?? null);

        return $root === '.' ? '' : $root.'/';
    }

    /** Unknown (nexusd does not answer) counts as present: the plan only warns about what it knows. */
    private function exists(Service $service, string $path): bool
    {
        try {
            $stat = $this->cells->call($service->getEnvironment(), 'files.stat', ['service' => null, 'path' => '/www/'.$this->root($service).$path]);

            return ($stat['type'] ?? 'file') === 'file';
        } catch (\App\Nexusd\NexusdException $e) {
            return !in_array($e->errorCode, ['files.not_found', 'files.path_invalid'], true);
        } catch (\Throwable) {
            return true;
        }
    }
}
