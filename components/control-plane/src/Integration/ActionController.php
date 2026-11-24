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
use App\Entity\IntegrationAction;
use App\Entity\IntegrationCard;
use App\Entity\IntegrationSubscription;
use App\Entity\User;
use App\Integration\Net\OutboundFailure;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Outbound actions ("custom API queries") of an integration: typed request templates, response mapping and the test run (contracts/integrations.md, section 4). */
final class ActionController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Integrations $integrations,
        private readonly Definitions $definitions,
        private readonly ActionRunner $runner,
        private readonly Automations $automations,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/system/integrations/{integrationId}/actions', 'listIntegrationActions', 'integration.read')]
    public function list(string $integrationId, Request $request): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $views = array_map($this->integrations->actionView(...), $this->em->getRepository(IntegrationAction::class)->findBy(['integrationId' => $i->id], ['key' => 'ASC']));

        return $this->json(Page::from($request)->slice($views, static fn (array $a) => $a['key'].' '.($a['name'] ?? '')));
    }

    #[Op('POST', '/system/integrations/{integrationId}/actions', 'createIntegrationAction', 'integration.manage')]
    public function create(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $b = Body::from($request)->all();
        $def = $this->definitions->action($b);
        $this->em->getRepository(IntegrationAction::class)->findOneBy(['integrationId' => $i->id, 'key' => $def['key']]) === null || throw ProblemException::conflict('integrationaction.exists');
        $action = new IntegrationAction($i->id, $def['key'], $def, ($b['enabled'] ?? true) !== false);
        $this->em->persist($action);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.action.created', $i->id, ['integration' => $i->key, 'action' => $action->key, 'side_effects' => $def['sideEffects']]);
        $def['safeForAutomations'] && $this->audit->record($user->getEmail(), 'integration.action.marked_safe', $i->id, ['integration' => $i->key, 'action' => $action->key]);

        return $this->json($this->integrations->actionView($action), 201);
    }

    #[Op('GET', '/system/integrations/{integrationId}/actions/{actionKey}', 'getIntegrationAction', 'integration.read')]
    public function show(string $integrationId, string $actionKey): JsonResponse
    {
        return $this->json($this->integrations->actionView($this->integrations->action($this->integrations->find($integrationId), $actionKey)));
    }

    #[Op('PUT', '/system/integrations/{integrationId}/actions/{actionKey}', 'updateIntegrationAction', 'integration.manage')]
    public function update(string $integrationId, string $actionKey, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $action = $this->integrations->action($i, $actionKey);
        $b = Body::from($request)->all();
        ($b['key'] ?? $actionKey) === $actionKey || throw ProblemException::invalid('key', 'immutable');
        $def = $this->definitions->action($b + ['key' => $actionKey]);
        $wasSafe = $action->def['safeForAutomations'] ?? false;
        if (($action->def['sideEffects'] ?? 'read') === 'read' && $def['sideEffects'] === 'write') {
            $def['safeForAutomations'] = false; // the mark does not survive a change to `write`; cards need a reading action
            foreach ($this->em->getRepository(IntegrationCard::class)->findBy(['integrationId' => $i->id]) as $card) {
                ($card->def['actionKey'] ?? null) === $actionKey && $card->enabled = false;
            }
        }
        $action->replace($def, ($b['enabled'] ?? $action->enabled) !== false);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'integration.action.updated', $i->id, ['integration' => $i->key, 'action' => $actionKey, 'side_effects' => $def['sideEffects']]);
        $def['safeForAutomations'] && !$wasSafe && $this->audit->record($user->getEmail(), 'integration.action.marked_safe', $i->id, ['integration' => $i->key, 'action' => $actionKey]);

        return $this->json($this->integrations->actionView($action));
    }

    #[Op('DELETE', '/system/integrations/{integrationId}/actions/{actionKey}', 'deleteIntegrationAction', 'integration.manage')]
    public function delete(string $integrationId, string $actionKey, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $action = $this->integrations->action($i, $actionKey);
        $count = count($this->automations->usingIntegration($i->key, $action->key));
        foreach ($this->em->getRepository(IntegrationCard::class)->findBy(['integrationId' => $i->id]) as $card) {
            ($card->def['actionKey'] ?? null) === $action->key && ++$count;
        }
        foreach ($this->em->getRepository(IntegrationSubscription::class)->findBy(['integrationId' => $i->id]) as $sub) {
            ($sub->def['target']['actionKey'] ?? null) === $action->key && ++$count;
        }
        $steps = [['plan.delete_integration_action', ['action' => $action->key]]];
        $count === 0 || $steps[] = ['plan.integration_automations_broken', ['count' => $count]];

        return $this->planOrJob($request, new Plan('integration.action.delete', $steps, true), fn () => $this->jobs->enqueue('integration.action_delete', $user, $action->key, ['actionId' => $action->id], null, ['type' => 'integration', 'id' => $i->id]));
    }

    #[Op('POST', '/system/integrations/{integrationId}/actions/{actionKey}/test', 'testIntegrationAction', 'integration.manage')]
    public function test(string $integrationId, string $actionKey, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $i = $this->integrations->find($integrationId);
        $action = $this->integrations->action($i, $actionKey);
        $b = Body::from($request);
        $input = $b->optionalObject('input') ?? [];
        $live = $b->optionalBool('live') ?? false;
        $preview = $this->runner->preview($i, $action, $input);
        $result = ['live' => $live, 'request' => $preview['request'] + ['headers' => new \stdClass()], 'warnings' => $preview['warnings'], 'response' => null, 'error' => null];
        if ($live) {
            if (($action->def['sideEffects'] ?? 'read') === 'write' && ($b->optionalBool('confirmWrite') ?? false) !== true) {
                throw new ProblemException(422, 'integrationaction.write_not_confirmed');
            }
            try {
                $r = $this->runner->run($i, $action, $input, ['run' => 'test', 'step' => 'test'], false, $user->getEmail(), true);
                $result['response'] = ['httpStatus' => $r['status'], 'durationMs' => $r['durationMs'], 'bodyExcerpt' => ActionRunner::excerpt($r['response']['json'], $r['response']['body']), 'output' => (object) \App\Automation\Redact::data($r['output'])];
            } catch (OutboundFailure $f) {
                $result['error'] = ['code' => $f->errorCode, 'params' => $f->params === [] ? new \stdClass() : $f->params];
            }
        }
        $this->audit->record($user->getEmail(), 'integration.tested', $i->id, ['integration' => $i->key, 'action' => $actionKey, 'live' => $live]);

        return $this->json($result);
    }
}
