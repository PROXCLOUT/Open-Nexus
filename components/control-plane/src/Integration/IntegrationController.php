<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Integration;
use App\Entity\IntegrationAction;
use App\Entity\IntegrationCard;
use App\Entity\IntegrationRoute;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use App\Integration\Net\EgressGuard;
use App\Integration\Net\Outbound;
use App\Integration\Net\OutboundFailure;
use App\Integration\Net\UnsafeEgress;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Integrations of operators (ADR-0013): connection, templates, secrets, connection test and the emergency switch. Parts (routes, actions, …) have their own controllers. */
final class IntegrationController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Integrations $integrations,
        private readonly Definitions $definitions,
        private readonly Vault $vault,
        private readonly Outbound $outbound,
        private readonly EgressGuard $guard,
        private readonly Automations $automations,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    #[Op('GET', '/system/integrations', 'listIntegrations', 'integration.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('i')->from(Integration::class, 'i');
        if (($enabled = $request->query->get('enabled')) !== null) {
            $qb->andWhere('i.enabled = :e')->setParameter('e', filter_var($enabled, FILTER_VALIDATE_BOOLEAN));
        }
        if (is_string($status = $request->query->get('status'))) {
            $status === 'disabled' ? $qb->andWhere('i.enabled = false') : $qb->andWhere('i.enabled = true AND i.state = :s')->setParameter('s', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'i', ['i.name', 'i.key'], ['name' => 'i.name', 'key' => 'i.key', 'createdAt' => 'i.createdAt', 'lastCheckAt' => 'i.updatedAt'], 'name', fn (Integration $i) => $this->integrations->view($i)));
    }

    #[Op('GET', '/system/integrations/templates', 'listIntegrationTemplates', 'integration.read')]
    public function templates(Request $request): JsonResponse
    {
        $items = Templates::all();

        return $this->json(Page::from($request)->envelope($items, count($items)));
    }

    #[Op('POST', '/system/integrations', 'createIntegration', 'integration.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request)->all();
        $key = $b['key'] ?? null;
        is_string($key) && preg_match(Definitions::KEY, $key) === 1 || throw ProblemException::invalid('key', '^[a-z][a-z0-9_]{1,30}$');
        $this->integrations->byKey($key) === null || throw ProblemException::conflict('integration.exists');
        $template = ($b['applyTemplate'] ?? false) === true ? Templates::find((string) ($b['templateId'] ?? '')) ?? throw ProblemException::notFound('integrationtemplate.not_found') : null;
        $d = $this->definitions->integration($b);
        $integration = new Integration($key, $d['name'], $d['description'], $d['templateId'], $d['baseUrl'], $d['healthPath'], $d['egress'], $d['auth'], $d['defaultHeaders'], $d['timeoutSeconds'], $d['rateLimit'], $d['retentionDays'], $d['sso'], false, $user->getEmail());
        $this->em->persist($integration);
        $this->em->flush();
        if ($template !== null) {
            $this->applyTemplate($integration, $template);
        }
        if ($d['enabled']) {
            $this->enable($integration);
        }
        $this->audit->record($user->getEmail(), 'integration.created', $integration->id, ['key' => $key, 'template' => $d['templateId']]);

        return $this->json($this->integrations->view($integration), 201);
    }

    #[Op('GET', '/system/integrations/{integrationId}', 'getIntegration', 'integration.read')]
    public function show(string $integrationId): JsonResponse
    {
        return $this->json($this->integrations->view($this->integrations->find($integrationId)));
    }

    #[Op('PUT', '/system/integrations/{integrationId}', 'updateIntegration', 'integration.manage')]
    public function update(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $integration = $this->integrations->find($integrationId);
        $ifMatch = trim((string) $request->headers->get('If-Match'), ' "');
        $ifMatch === '' || $ifMatch === (string) $integration->version || throw ProblemException::conflict('integration.version_conflict', ['version' => $integration->version]);
        $b = Body::from($request)->all();
        ($b['key'] ?? $integration->key) === $integration->key || throw ProblemException::invalid('key', 'immutable');
        $d = $this->definitions->integration($b + ['enabled' => $integration->enabled]);
        $changed = array_keys(array_filter(['name' => $d['name'] !== $integration->name, 'baseUrl' => $d['baseUrl'] !== $integration->baseUrl, 'egressAllowlist' => $d['egress'] !== $integration->egress, 'auth' => $d['auth'] !== $integration->auth, 'defaultHeaders' => $d['defaultHeaders'] !== $integration->defaultHeaders]));
        $integration->name = $d['name'];
        $integration->description = $d['description'];
        $integration->templateId = $d['templateId'] ?? $integration->templateId;
        $integration->baseUrl = $d['baseUrl'];
        $integration->healthPath = $d['healthPath'];
        $integration->egress = $d['egress'];
        $integration->auth = $d['auth'];
        $integration->defaultHeaders = $d['defaultHeaders'];
        $integration->timeoutSeconds = $d['timeoutSeconds'];
        $integration->rateLimit = $d['rateLimit'];
        $integration->retentionDays = $d['retentionDays'];
        $integration->sso = $d['sso'];
        ++$integration->version;
        $integration->touch();
        if ($d['enabled'] && !$integration->enabled) {
            $this->enable($integration);
        } elseif (!$d['enabled']) {
            $integration->enabled = false;
        }
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.updated', $integration->id, ['key' => $integration->key, 'fields' => $changed, 'version' => $integration->version]);

        return $this->json($this->integrations->view($integration));
    }

    #[Op('PATCH', '/system/integrations/{integrationId}', 'setIntegrationEnabled', 'integration.manage')]
    public function setEnabled(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $integration = $this->integrations->find($integrationId);
        $enabled = Body::from($request)->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'required');
        if ($enabled) {
            $this->enable($integration);
        } else {
            $integration->enabled = false; // the emergency switch: effective at once, no plan
            $integration->touch();
            $this->em->flush();
        }
        $this->audit->record($user->getEmail(), $enabled ? 'integration.enabled' : 'integration.disabled', $integration->id, ['key' => $integration->key, 'by' => 'user']);

        return $this->json($this->integrations->view($integration));
    }

    #[Op('DELETE', '/system/integrations/{integrationId}', 'deleteIntegration', 'integration.manage')]
    public function delete(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $integration = $this->integrations->find($integrationId);
        $using = $this->automations->usingIntegration($integration->key);
        $steps = [['plan.delete_integration', ['name' => $integration->name]]];
        $using === [] || $steps[] = ['plan.integration_automations_broken', ['count' => count($using)]];

        return $this->planOrJob(
            $request,
            new Plan('integration.delete', $steps, true),
            fn () => $this->jobs->enqueue('integration.delete', $user, $integration->name, ['integrationId' => $integration->id], null, ['type' => 'integration', 'id' => $integration->id]),
        );
    }

    #[Op('POST', '/system/integrations/{integrationId}/test', 'testIntegration', 'integration.manage')]
    public function test(string $integrationId, #[CurrentUser] User $user): JsonResponse
    {
        $integration = $this->integrations->find($integrationId);
        $checks = [];
        $code = null;
        $params = [];
        $hosts = Outbound::allowedHosts($integration);
        try {
            $this->guard->check($integration->baseUrl, $hosts);
            $checks[] = ['name' => 'dns', 'ok' => true, 'code' => null, 'httpStatus' => null, 'durationMs' => null];
            $checks[] = ['name' => 'ssrf', 'ok' => true, 'code' => null, 'httpStatus' => null, 'durationMs' => null];
        } catch (UnsafeEgress $e) {
            $dns = $e->reason === 'unresolvable';
            $checks[] = ['name' => 'dns', 'ok' => !$dns, 'code' => $dns ? 'integration.unresolvable' : null, 'httpStatus' => null, 'durationMs' => null];
            $checks[] = ['name' => 'ssrf', 'ok' => $dns, 'code' => $dns ? null : 'integration.url_forbidden', 'httpStatus' => null, 'durationMs' => null];
            $code = $dns ? 'integration.unresolvable' : 'integration.url_forbidden';
            $params = ['reason' => $e->reason];
        }
        if ($code === null) {
            $tls = $authOk = $requestOk = true;
            $status = null;
            $duration = null;
            $authCode = $requestCode = null;
            try {
                $r = $this->outbound->send($integration, 'GET', $integration->healthPath ?? '/', timeout: min($integration->timeoutSeconds, 15), maxBytes: 262144);
                $status = $r['status'];
                $duration = $r['durationMs'];
                $authOk = !in_array($status, [401, 403], true);
                $authOk || $authCode = 'integration.auth_failed';
                $requestOk = $status < 400;
                $requestOk || $requestCode = 'integration.http_status';
                $code = $authOk ? ($requestOk ? null : $requestCode) : $authCode;
                $params = $code === null ? [] : ['httpStatus' => $status];
            } catch (OutboundFailure $f) {
                $code = $f->errorCode;
                $params = $f->params;
                $tls = !in_array($f->errorCode, ['integration.unreachable', 'integration.timeout'], true);
                $authOk = !in_array($f->errorCode, ['integration.auth_failed', 'integration.secret_missing'], true);
                $requestOk = false;
                $authCode = $authOk ? null : $f->errorCode;
                $requestCode = $f->errorCode;
            }
            $checks[] = ['name' => 'tls', 'ok' => $tls, 'code' => $tls ? null : $code, 'httpStatus' => null, 'durationMs' => null];
            $checks[] = ['name' => 'auth', 'ok' => $authOk, 'code' => $authCode, 'httpStatus' => null, 'durationMs' => null];
            $checks[] = ['name' => 'request', 'ok' => $requestOk && $authOk, 'code' => $requestCode, 'httpStatus' => $status, 'durationMs' => $duration];
        }
        $ok = $code === null;
        $this->integrations->outcome($integration, $ok, $code, $params);
        $this->audit->record($user->getEmail(), 'integration.tested', $integration->id, ['key' => $integration->key, 'ok' => $ok, 'code' => $code]);

        return $this->json(['ok' => $ok, 'checks' => $checks, 'status' => $this->integrations->status($integration)]);
    }

    #[Op('GET', '/system/integrations/{integrationId}/secrets', 'listIntegrationSecrets', 'integration.read')]
    public function secrets(string $integrationId, Request $request): JsonResponse
    {
        $page = Page::from($request);

        return $this->json($page->slice($this->integrations->secrets($this->integrations->find($integrationId)), static fn (array $s) => $s['name']));
    }

    #[Op('PUT', '/system/integrations/{integrationId}/secrets/{secretName}', 'setIntegrationSecret', 'integration.manage')]
    public function setSecret(string $integrationId, string $secretName, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $integration = $this->integrations->find($integrationId);
        preg_match('/^[a-z][a-z0-9_]{0,31}$/', $secretName) === 1 || throw ProblemException::notFound('integrationsecret.not_found');
        $b = Body::from($request);
        $generate = $b->optionalBool('generate') ?? false;
        $value = $b->optionalString('value', 1, 4096);
        $generate !== ($value !== null) || throw ProblemException::invalid('value', 'exactly one of value or generate');
        $value ??= Vault::generate();
        $this->vault->set($integration, $secretName, $value);
        $this->audit->log($generate ? 'integration.secret.generated' : 'integration.secret.set', ['actor' => $user->getEmail(), 'category' => 'secret', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['integration' => $integration->key, 'name' => $secretName]]);
        $meta = array_values(array_filter($this->integrations->secrets($integration), static fn (array $s) => $s['name'] === $secretName))[0];

        return $this->json($meta + ($generate ? ['value' => $value] : []));
    }

    #[Op('DELETE', '/system/integrations/{integrationId}/secrets/{secretName}', 'deleteIntegrationSecret', 'integration.manage')]
    public function deleteSecret(string $integrationId, string $secretName, #[CurrentUser] User $user): Response
    {
        $integration = $this->integrations->find($integrationId);
        $this->vault->has($integration, $secretName) || throw ProblemException::notFound('integrationsecret.not_found');
        $usage = array_values(array_filter($this->integrations->secrets($integration), static fn (array $s) => $s['name'] === $secretName))[0]['usedBy'];
        $usage === [] || throw ProblemException::conflict('integration.secret_in_use', ['usedBy' => implode(',', $usage)]);
        $this->vault->remove($integration, $secretName);
        $this->audit->log('integration.secret.deleted', ['actor' => $user->getEmail(), 'category' => 'secret', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['integration' => $integration->key, 'name' => $secretName]]);

        return new Response(status: 204);
    }

    /** Switching on needs every referenced secret (`409 integration.secret_missing`) */
    private function enable(Integration $integration): void
    {
        $missing = $this->integrations->missingSecrets($integration);
        $missing === [] || throw ProblemException::conflict('integration.secret_missing', ['name' => $missing[0], 'count' => count($missing)]);
        $integration->enabled = true;
        $integration->touch();
        $this->em->flush();
    }

    /** @param array<string, mixed> $template */
    private function applyTemplate(Integration $integration, array $template): void
    {
        foreach ((array) ($template['routes'] ?? []) as $r) {
            $this->em->persist(new IntegrationRoute($integration->id, $r['key'], $this->definitions->route($r, $integration->key), false));
        }
        foreach ((array) ($template['actions'] ?? []) as $a) {
            $this->em->persist(new IntegrationAction($integration->id, $a['key'], $this->definitions->action($a), false));
        }
        foreach ((array) ($template['cards'] ?? []) as $c) {
            $this->em->persist(new IntegrationCard($integration->id, $c['key'], $this->definitions->card($c), false));
        }
        $this->em->flush();
    }
}
