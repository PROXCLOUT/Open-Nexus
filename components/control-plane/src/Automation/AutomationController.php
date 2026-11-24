<?php

declare(strict_types=1);

namespace App\Automation;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Api\ProblemException as Problem;
use App\Audit\Audit;
use App\Entity\Approval;
use App\Entity\Automation;
use App\Entity\AutomationRun;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Automations (ADR-0008): definitions, switch, manual start, trial run, history of runs. The engine itself is `Engine`. */
final class AutomationController extends ApiController
{
    public const MAX_PER_SUBSCRIPTION = 25;
    public const MAX_PLATFORM = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly DefinitionValidator $validator,
        private readonly Engine $engine,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly Secrets $secrets,
    ) {
    }

    #[Op('GET', '/automations', 'listAutomations', 'automation.read')]
    public function list(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $subscriptionId = $request->query->get('subscriptionId');
        $platformOnly = $request->query->get('scope') === 'platform';
        $platformOnly && !$this->access->grants()->operator && throw new ProblemException(403, 'auth.forbidden', ['capability' => 'automation.platform']);
        $enabled = $request->query->has('enabled') ? filter_var($request->query->get('enabled'), FILTER_VALIDATE_BOOL) : null;

        $items = array_values(array_filter(
            $this->em->getRepository(Automation::class)->findAll(),
            fn (Automation $a) => $this->access->grants()->canSee($a)
                && ($platformOnly ? $a->isPlatform() : true)
                && (!is_string($subscriptionId) || $a->subscriptionId() === $subscriptionId)
                && ($enabled === null || $a->isEnabled() === $enabled),
        ));
        $sort = $page->sortField(['name', 'updatedAt', 'lastRunAt'], 'name');
        $key = static fn (Automation $a) => match (ltrim($sort, '-')) {
            'updatedAt' => $a->getUpdatedAt()->getTimestamp(),
            'lastRunAt' => $a->getLastRunAt()?->getTimestamp() ?? 0,
            default => mb_strtolower($a->getName()),
        };
        usort($items, static fn (Automation $a, Automation $b) => (str_starts_with($sort, '-') ? -1 : 1) * ($key($a) <=> $key($b)));

        return $this->json($page->slice(array_map(fn (Automation $a) => $this->view($a, $request), $items), static fn (array $a) => $a['name'].' '.($a['description'] ?? '')));
    }

    #[Op('POST', '/automations', 'createAutomation', 'automation.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request)->all();
        array_key_exists('subscriptionId', $body) || throw Problem::invalid('subscriptionId', 'required (null = platform-wide)');
        $subscriptionId = $body['subscriptionId'];
        $subscription = null;
        if ($subscriptionId === null) {
            $this->access->require(null, 'automation.platform');
        } else {
            is_string($subscriptionId) || throw Problem::invalid('subscriptionId', 'string or null');
            $subscription = $this->access->load(Subscription::class, $subscriptionId, 'automation.manage');
        }
        $definition = $this->validator->validate($body, $subscription === null);
        $count = $this->em->getRepository(Automation::class)->count(['subscriptionId' => $subscription?->getId()]);
        $count < ($subscription === null ? self::MAX_PLATFORM : self::MAX_PER_SUBSCRIPTION) || throw new ProblemException(422, 'automation.invalid', ['stepId' => '', 'reason' => 'limit_reached']);

        $automation = new Automation($subscription?->getId(), $subscription?->customerId(), $definition['name'], $definition['description'], $definition['enabled'], $definition['trigger'], $definition['steps'], $user->getEmail(), $user->getId());
        $secret = null;
        if ($definition['trigger']['type'] === 'webhook') {
            $secret = 'whsec_'.bin2hex(random_bytes(24));
            $automation->setWebhook(bin2hex(random_bytes(16)), $this->secrets->encrypt($secret));
        }
        $this->em->persist($automation);
        $this->audit->recordIds($user->getEmail(), 'automation.created', $automation->getId(), ['name' => $automation->getName(), 'trigger' => $definition['trigger']['type'], 'steps' => count($definition['steps']), 'enabled' => $automation->isEnabled()], $subscription?->customerId(), $subscription?->getId());
        $this->em->flush();

        return $this->json($this->view($automation, $request) + ($secret === null ? [] : ['webhookSecret' => $secret]), 201);
    }

    #[Op('GET', '/automations/templates', 'listAutomationTemplates', 'automation.read')]
    public function templates(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $scope = $request->query->get('scope');
        $items = array_values(array_filter(Templates::all(), static fn (array $t) => !is_string($scope) || $t['scope'] === $scope));
        $this->access->grants()->operator || $items = array_values(array_filter($items, static fn (array $t) => $t['scope'] === 'subscription'));
        $sort = $page->sortField(['id', 'scope'], 'id');
        usort($items, static fn (array $a, array $b) => (str_starts_with($sort, '-') ? -1 : 1) * ($a[ltrim($sort, '-')] <=> $b[ltrim($sort, '-')]));

        return $this->json($page->slice($items, static fn (array $t) => $t['id'].' '.$t['definition']['name']));
    }

    #[Op('GET', '/automations/{automationId}', 'getAutomation', 'automation.read')]
    public function show(string $automationId, Request $request): JsonResponse
    {
        return $this->json($this->view($this->access->load(Automation::class, $automationId), $request));
    }

    #[Op('PUT', '/automations/{automationId}', 'updateAutomation', 'automation.manage')]
    public function update(string $automationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $raw = $request->headers->get('If-Match');
        if ($raw !== null && (int) trim($raw, "\" \t") !== $automation->getVersion()) {
            throw Problem::conflict('automation.version_conflict', ['version' => $automation->getVersion()]);
        }
        $body = Body::from($request)->all();
        array_key_exists('subscriptionId', $body) && $body['subscriptionId'] !== $automation->subscriptionId() && throw Problem::invalid('subscriptionId', 'immutable');
        $definition = $this->validator->validate($body, $automation->isPlatform());

        $was = $automation->getTriggerType();
        $automation->replace($definition['name'], $definition['description'], $definition['enabled'], $definition['trigger'], $definition['steps'], $user->getEmail(), $user->getId());
        if ($definition['trigger']['type'] !== 'webhook') {
            $automation->setWebhook(null, null);
        } elseif ($was !== 'webhook') {
            $automation->setWebhook(bin2hex(random_bytes(16)), null); // a secret is issued with `rotate-secret`: until then the URL answers 404
        }
        $this->audit->recordIds($user->getEmail(), 'automation.updated', $automation->getId(), ['name' => $automation->getName(), 'version' => $automation->getVersion(), 'trigger' => $definition['trigger']['type'], 'steps' => count($definition['steps']), 'enabled' => $automation->isEnabled()], $automation->customerId() ?: null, $automation->subscriptionId());
        $this->em->flush();

        return $this->json($this->view($automation, $request));
    }

    #[Op('PATCH', '/automations/{automationId}', 'setAutomationEnabled', 'automation.manage')]
    public function setEnabled(string $automationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $enabled = Body::from($request)->optionalBool('enabled') ?? throw Problem::invalid('enabled', 'required');
        $automation->setEnabled($enabled);
        $this->audit->recordIds($user->getEmail(), $enabled ? 'automation.enabled' : 'automation.disabled', $automation->getId(), ['name' => $automation->getName()], $automation->customerId() ?: null, $automation->subscriptionId());
        $this->em->flush();

        return $this->json($this->view($automation, $request));
    }

    #[Op('DELETE', '/automations/{automationId}', 'deleteAutomation', 'automation.manage')]
    public function delete(string $automationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $open = $this->em->getRepository(Approval::class)->count(['automationId' => $automationId, 'status' => Approval::PENDING]);

        return $this->planOrJob(
            $request,
            new Plan('automation.delete', [['plan.delete_automation', ['name' => $automation->getName()]], ...($open > 0 ? [['plan.reject_open_approvals', ['count' => $open]]] : [])], true),
            fn () => $this->jobs->enqueue('automation.delete', $user, $automation->getName(), ['automationId' => $automationId], $automation->isPlatform() ? null : $automation, ['type' => 'automation', 'id' => $automationId]),
        );
    }

    #[Op('POST', '/automations/{automationId}/webhook/rotate-secret', 'rotateAutomationWebhookSecret', 'automation.manage')]
    public function rotateSecret(string $automationId, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $automation->getTriggerType() === 'webhook' || throw Problem::conflict('automation.trigger_invalid');
        $secret = 'whsec_'.bin2hex(random_bytes(24));
        $automation->setWebhook($automation->getWebhookToken() ?? bin2hex(random_bytes(16)), $this->secrets->encrypt($secret));
        $this->audit->recordIds($user->getEmail(), 'automation.webhook_secret_rotated', $automation->getId(), ['name' => $automation->getName()], $automation->customerId() ?: null, $automation->subscriptionId());
        $this->em->flush();

        return $this->json(['secret' => $secret, 'rotatedAt' => Wire::iso(new \DateTimeImmutable())]);
    }

    #[Op('POST', '/automations/{automationId}/run', 'runAutomation', 'automation.manage')]
    public function run(string $automationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $params = Body::from($request)->optionalObject('params') ?? [];

        return $this->accepted($this->startJob($automation, $user, $params, null));
    }

    #[Op('POST', '/automations/{automationId}/test', 'testAutomation', 'automation.manage')]
    public function test(string $automationId, Request $request): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);

        return $this->json(DryRun::plan($automation, Body::from($request)->optionalObject('sample') ?? [])->toArray());
    }

    #[Op('GET', '/automations/{automationId}/runs', 'listAutomationRuns', 'automation.read')]
    public function runs(string $automationId, Request $request): JsonResponse
    {
        $this->access->load(Automation::class, $automationId);
        $qb = $this->em->createQueryBuilder()->select('r')->from(AutomationRun::class, 'r')->where('r.automationId = :a')->setParameter('a', $automationId);
        $status = $request->query->get('status');
        if (is_string($status)) {
            in_array($status, ['queued', 'running', 'waiting_approval', 'succeeded', 'failed', 'cancelled'], true) || throw Problem::invalid('status', 'run status');
            $qb->andWhere('r.status = :s')->setParameter('s', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'r', ['r.eventKey'], ['startedAt' => 'r.startedAt', 'status' => 'r.status'], '-startedAt', static fn (AutomationRun $r) => $r->toArray(false)));
    }

    #[Op('GET', '/automations/{automationId}/runs/{runId}', 'getAutomationRun', 'automation.read')]
    public function showRun(string $automationId, string $runId): JsonResponse
    {
        $this->access->load(Automation::class, $automationId);

        return $this->json($this->run_($automationId, $runId)->toArray(true));
    }

    #[Op('POST', '/automations/{automationId}/runs/{runId}/retry', 'retryAutomationRun', 'automation.manage')]
    public function retry(string $automationId, string $runId, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $run = $this->run_($automationId, $runId);
        $run->getStatus() === AutomationRun::FAILED || throw Problem::conflict('automationrun.not_retryable');

        return $this->accepted($this->startJob($automation, $user, $run->getTriggerParams(), $run));
    }

    #[Op('POST', '/automations/{automationId}/runs/{runId}/cancel', 'cancelAutomationRun', 'automation.manage')]
    public function cancel(string $automationId, string $runId, #[CurrentUser] User $user): JsonResponse
    {
        $automation = $this->access->load(Automation::class, $automationId);
        $run = $this->run_($automationId, $runId);
        $run->isFinished() && throw Problem::conflict('automationrun.not_cancellable');
        $this->engine->cancel($run, $user->getEmail());
        $this->audit->recordIds($user->getEmail(), 'automation.run_cancelled', $automation->getId(), ['run_id' => $run->getId()], $automation->customerId() ?: null, $automation->subscriptionId());

        return $this->json($run->toArray(true));
    }

    /** A manual start or a retry runs as a job: the person gets the job (and through it the run) */
    private function startJob(Automation $automation, User $user, array $params, ?AutomationRun $retryOf): \App\Entity\Job
    {
        $run = $this->engine->start($automation, $retryOf === null ? 'manual' : $retryOf->getTriggerType(), $retryOf?->getEventKey(), $params, null, $retryOf?->getDepth() ?? 0, $user->getEmail(), $retryOf, false)
            ?? throw Problem::conflict('automation.rate_limited');
        $this->audit->recordIds($user->getEmail(), $retryOf === null ? 'automation.run_started' : 'automation.run_retried', $automation->getId(), ['run_id' => $run->getId(), 'retry_of' => $retryOf?->getId()], $automation->customerId() ?: null, $automation->subscriptionId());

        return $this->jobs->enqueue('automation.run', $user, $automation->getName(), ['runId' => $run->getId()], $automation->isPlatform() ? null : $automation, ['type' => 'automation_run', 'id' => $run->getId()]);
    }

    private function run_(string $automationId, string $runId): AutomationRun
    {
        $run = $this->em->find(AutomationRun::class, $runId);

        return $run !== null && $run->getAutomationId() === $automationId ? $run : throw Problem::notFound('automationrun.not_found');
    }

    /** @return array<string, mixed> */
    private function view(Automation $automation, Request $request): array
    {
        $last = $this->em->createQuery('SELECT r FROM '.AutomationRun::class.' r WHERE r.automationId = :a ORDER BY r.startedAt DESC')->setParameter('a', $automation->getId())->setMaxResults(1)->getOneOrNullResult();

        return $automation->toArray(
            $request->getSchemeAndHttpHost(),
            $last === null ? null : ['id' => $last->getId(), 'status' => $last->getStatus(), 'startedAt' => \App\Entity\Wire::iso($last->getStartedAt())],
            $this->access->permissions($automation, ['automation.', 'approval.']),
        );
    }
}
