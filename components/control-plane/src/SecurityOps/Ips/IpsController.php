<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\IpsDecision;
use App\Entity\Node;
use App\Entity\User;
use App\Job\JobQueue;
use App\SecurityOps\SecAudit;
use App\SecurityOps\SectionChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tag `IntrusionPrevention` (operators): settings, engine switch, status, scenarios, bans, allowlist, numbers. */
final class IpsController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IpsSettings $ips,
        private readonly IpsEngine $engine,
        private readonly IpsDecisions $decisions,
        private readonly IpsAllowlist $allowlist,
        private readonly IpsStats $stats,
        private readonly SectionChanges $changes,
        private readonly SecAudit $audit,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/system/intrusion-prevention', 'getIntrusionPrevention', 'ips.read')]
    public function show(): JsonResponse
    {
        return $this->json($this->ips->view());
    }

    #[Op('PATCH', '/system/intrusion-prevention', 'updateIntrusionPrevention', 'ips.manage')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $changes = $body->object('changes');
        array_key_exists('engine', $changes) && throw new ProblemException(422, 'ips.use_switch_engine');
        $old = array_column($this->allowlist->entries(), 'cidr');
        if (isset($changes['allowlist'])) {
            is_array($changes['allowlist']) && array_is_list($changes['allowlist']) || throw ProblemException::invalid('allowlist', 'list');
            $changes['allowlist'] = $this->allowlist->fromSettings($changes['allowlist'], $user->getEmail());
        }
        $view = $this->changes->patch('intrusionPrevention', Body::of(['version' => $body->int('version', 0), 'changes' => $changes]), $user, fn () => $this->ips->view(), fn (int $v, array $c) => $this->ips->section()->patch($v, $c));
        foreach (array_diff(array_column($this->allowlist->entries(), 'cidr'), $old) as $cidr) {
            $this->decisions->liftWithin($cidr);
            $this->audit->log($user, 'ips.allowlist.changed', $cidr, ['change' => 'added', 'cidr' => $cidr], null, 'security');
        }
        foreach (array_diff($old, array_column($this->allowlist->entries(), 'cidr')) as $cidr) {
            $this->audit->log($user, 'ips.allowlist.changed', $cidr, ['change' => 'removed', 'cidr' => $cidr], null, 'security');
        }
        $this->engine->push();

        return $this->json($view);
    }

    #[Op('POST', '/system/intrusion-prevention/engine', 'switchIntrusionPreventionEngine', 'ips.manage')]
    public function switchEngine(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $to = $body->string('engine', 1, 20);
        in_array($to, IpsSettings::ENGINES, true) || throw ProblemException::invalid('engine', 'one of: '.implode(', ', IpsSettings::ENGINES));
        $ids = $body->optionalList('nodeIds', 1, 100) ?? [];
        $all = $this->em->getRepository(Node::class)->findAll();
        $nodes = $ids === [] ? $all : array_values(array_filter($all, static fn (Node $n) => in_array($n->getId(), $ids, true)));
        count($nodes) === ($ids === [] ? count($all) : count(array_unique($ids))) || throw ProblemException::invalid('nodeIds', 'unknown node');
        array_filter($nodes, fn (Node $n) => $this->ips->engineOf($n->getId()) !== $to) !== [] || throw ProblemException::conflict('ips.engine_unchanged');

        return $this->planOrJob($request, $this->engine->switchPlan($to, $nodes), fn () => $this->jobs->enqueue('ips.engine.switch', $user, $to, ['engine' => $to, 'nodeIds' => array_values($ids)]));
    }

    #[Op('GET', '/system/intrusion-prevention/status', 'getIntrusionPreventionStatus', 'ips.read')]
    public function status(Request $request): JsonResponse
    {
        return $this->json($this->engine->status($request->getClientIp()));
    }

    #[Op('GET', '/system/intrusion-prevention/scenarios', 'listIpsScenarios', 'ips.read')]
    public function scenarios(Request $request): JsonResponse
    {
        $items = $this->engine->scenarios();
        if (is_string($enabled = $request->query->get('enabled')) && $enabled !== '') {
            $want = in_array($enabled, ['true', '1'], true);
            $items = array_values(array_filter($items, static fn (array $s) => $s['enabled'] === $want));
        }
        $page = Page::from($request);
        $sort = $page->sortField(['id', 'enabled'], 'id');
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => $a[$field] <=> $b[$field]);
        str_starts_with($sort, '-') && $items = array_reverse($items);

        return $this->json($page->slice($items, static fn (array $s) => $s['id'].' '.$s['source']));
    }

    #[Op('PATCH', '/system/intrusion-prevention/scenarios/{scenarioId}', 'updateIpsScenario', 'ips.manage')]
    public function updateScenario(string $scenarioId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $scenario = $this->engine->updateScenario($scenarioId, $body);
        $this->audit->log($user, 'ips.scenario.updated', $scenarioId, ['fields' => implode(',', array_keys($body->all()))]);

        return $this->json($scenario);
    }

    #[Op('GET', '/system/intrusion-prevention/decisions', 'listIpsDecisions', 'ips.read')]
    public function decisions(Request $request): JsonResponse
    {
        $this->prune();

        return $this->json($this->decisions->list($request));
    }

    #[Op('POST', '/system/intrusion-prevention/decisions', 'createIpsDecision', 'ips.manage')]
    public function createDecision(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->prune();
        $decision = $this->decisions->create(Body::from($request), $user, $request->getClientIp());
        $this->audit->log($user, 'ips.decision.created', $decision->id, ['target' => $decision->target, 'origin' => 'manual', 'expiresAt' => $decision->expiresAt->format('Y-m-d\TH:i:s\Z')], null, 'security');

        return $this->json($this->decisions->view($decision), 201);
    }

    #[Op('DELETE', '/system/intrusion-prevention/decisions/{decisionId}', 'deleteIpsDecision', 'ips.manage')]
    public function deleteDecision(string $decisionId, #[CurrentUser] User $user): JsonResponse
    {
        $decision = $this->decisions->find($decisionId);
        $this->decisions->revoke($decision);
        $this->audit->log($user, 'ips.decision.deleted', $decision->id, ['target' => $decision->target, 'origin' => $decision->origin], null, 'security');

        return new JsonResponse(null, 204);
    }

    #[Op('POST', '/system/intrusion-prevention/decisions/{decisionId}/trust', 'trustIpsDecision', 'ips.manage')]
    public function trust(string $decisionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $decision = $this->decisions->find($decisionId);
        $body = Body::from($request);
        $note = $body->optionalString('note', 3, 200) ?? 'trusted_from_ban';
        $expires = $this->expiry($body);
        try {
            $entry = $this->allowlist->add($decision->target, $note, $expires, 'trusted_from_ban', $user->getEmail());
        } catch (ProblemException $e) {
            $e->errorCode === 'ips.allowlist_exists' || throw $e;
            $entry = array_values(array_filter($this->allowlist->entries(), fn (array $x) => $x['cidr'] === $decision->target))[0];
        }
        $decision->active && $this->decisions->revoke($decision);
        $this->decisions->liftWithin($decision->target);
        $this->audit->log($user, 'ips.decision.deleted', $decision->id, ['target' => $decision->target, 'origin' => $decision->origin], null, 'security');
        $this->audit->log($user, 'ips.allowlist.changed', $entry['cidr'], ['change' => 'added', 'cidr' => $entry['cidr'], 'via' => 'trust'], null, 'security');
        $this->engine->push();

        return $this->json($entry, 201);
    }

    #[Op('GET', '/system/intrusion-prevention/stats', 'getIpsStats', 'ips.read')]
    public function statistics(Request $request): JsonResponse
    {
        return $this->json($this->stats->get($request));
    }

    #[Op('GET', '/system/intrusion-prevention/allowlist', 'listIpsAllowlist', 'ips.read')]
    public function listAllowlist(Request $request): JsonResponse
    {
        $this->prune();
        $items = $this->allowlist->entries();
        $page = Page::from($request);
        $sort = $page->sortField(['createdAt', 'expiresAt'], 'createdAt');
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => strcmp((string) $a[$field], (string) $b[$field]));
        str_starts_with($sort, '-') && $items = array_reverse($items);

        return $this->json($page->slice($items, static fn (array $e) => $e['cidr'].' '.($e['note'] ?? '')));
    }

    #[Op('POST', '/system/intrusion-prevention/allowlist', 'createIpsAllowlistEntry', 'ips.manage')]
    public function createAllowlist(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $body = Body::from($request);
        $entry = $this->allowlist->add($body->string('cidr', 2, 64), $body->string('note', 3, 200), $this->expiry($body), 'manual', $user->getEmail());
        $lifted = $this->decisions->liftWithin($entry['cidr']);
        $this->audit->log($user, 'ips.allowlist.changed', $entry['cidr'], ['change' => 'added', 'cidr' => $entry['cidr'], 'lifted' => $lifted], null, 'security');
        $this->engine->push();

        return $this->json($entry, 201);
    }

    #[Op('DELETE', '/system/intrusion-prevention/allowlist/{ipsAllowlistId}', 'deleteIpsAllowlistEntry', 'ips.manage')]
    public function deleteAllowlist(string $ipsAllowlistId, #[CurrentUser] User $user): JsonResponse
    {
        $entry = $this->allowlist->remove($ipsAllowlistId);
        $this->audit->log($user, 'ips.allowlist.changed', $entry['cidr'], ['change' => 'removed', 'cidr' => $entry['cidr']], null, 'security');
        $this->engine->push();

        return new JsonResponse(null, 204);
    }

    /** Expired allowlist entries are dropped and the nodes get the shorter list */
    private function prune(): void
    {
        $this->allowlist->prune() && $this->engine->push();
    }

    private function expiry(Body $body): ?\DateTimeImmutable
    {
        $raw = $body->optionalString('expiresAt', 10, 40);
        if ($raw === null) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $raw) ?: throw ProblemException::invalid('expiresAt', 'date-time');
        $at > new \DateTimeImmutable() || throw ProblemException::invalid('expiresAt', 'in the future');

        return $at;
    }
}
