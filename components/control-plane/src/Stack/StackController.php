<?php

declare(strict_types=1);

namespace App\Stack;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Domain\DnsTarget;
use App\Domain\DomainRenamer;
use App\Domain\DomainZones;
use App\Domain\Hostnames;
use App\Domain\TemporaryAddresses;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Stack;
use App\Entity\StackRevision;
use App\Entity\User;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Project\Environments;
use App\Security\Access;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Own Compose stacks from private GitHub repositories (ADR-0030, Tag `Stacks`). Operators only (`stack.read`, `stack.manage`: no customer role holds them),
 * behind the module switch `stacks`. Every change needs a fresh confirmation (`x-reauth` in the contract).
 */
final class StackController extends ApiController
{
    private const SORTABLE = ['name' => 's.name', 'createdAt' => 's.createdAt', 'status' => 's.status'];
    private const NAME = '/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,40}$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly StackViews $views,
        private readonly StackKeys $keys,
        private readonly StackRunner $runner,
        private readonly StackVariables $variables,
        private readonly StackQuota $quota,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly Cells $cells,
        private readonly Hostnames $hostnames,
        private readonly DnsTarget $dnsTarget,
        private readonly DomainZones $zones,
        private readonly DomainRenamer $renamer,
        private readonly Usage $usage,
        private readonly TemporaryAddresses $addresses,
    ) {
    }

    #[Op('GET', '/stacks', 'listStacks', 'stack.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('s')->from(Stack::class, 's');
        foreach (['environmentId' => 'IDENTITY(s.environment)', 'status' => 's.status'] as $param => $field) {
            if (is_string($value = $request->query->get($param)) && $value !== '') {
                $qb->andWhere($field.' = :'.$param)->setParameter($param, $value);
            }
        }

        return $this->json(Page::from($request)->query($qb, 's', ['s.name', 's.repo'], self::SORTABLE, 'name', fn (Stack $s): array => $this->views->view($s, false)));
    }

    #[Op('POST', '/environments/{environmentId}/stacks', 'createStack', 'stack.manage')]
    public function create(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $environment->getProject()->getIsolation() === \App\Entity\Isolation::Standard || throw ProblemException::conflict('container.runtime_unsupported_tier');
        $body = Body::from($request);
        $name = $body->string('name', 1, 41);
        preg_match(self::NAME, $name) === 1 || throw ProblemException::invalid('name', self::NAME);
        $this->em->getRepository(Stack::class)->findOneBy(['environment' => $environment, 'name' => $name]) !== null && throw ProblemException::conflict('stack.exists');

        $stack = new Stack($environment, $name, StackRefs::repo($body->string('repo', 1, 255)), StackRefs::rule($body->string('ref', 1, 255)));
        $this->keys->ensure($stack, $user->getEmail()); // before anything is stored: no node, no stack
        $this->em->persist($stack);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'stack.created', $name, ['stackId' => $stack->getId(), 'repo' => $stack->getRepo(), 'ref' => $stack->getRef()], $stack->getEnvironment()->getSubscription());

        return $this->json($this->views->view($stack), 201);
    }

    #[Op('GET', '/stacks/{stackId}', 'getStack', 'stack.read')]
    public function show(string $stackId): JsonResponse
    {
        return $this->json($this->views->view($this->stack($stackId)));
    }

    #[Op('PATCH', '/stacks/{stackId}', 'updateStack', 'stack.manage')]
    public function update(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $name = $body->optionalString('name', 1, 41) ?? $stack->getName();
        preg_match(self::NAME, $name) === 1 || throw ProblemException::invalid('name', self::NAME);
        $other = $this->em->getRepository(Stack::class)->findOneBy(['environment' => $stack->getEnvironment(), 'name' => $name]);
        $other === null || $other->getId() === $stack->getId() || throw ProblemException::conflict('stack.exists');
        $repo = $body->optionalString('repo', 1, 255) === null ? $stack->getRepo() : StackRefs::repo($body->string('repo', 1, 255));
        $ref = $body->optionalString('ref', 1, 255) === null ? $stack->getRef() : StackRefs::rule($body->string('ref', 1, 255));
        if ($repo !== $stack->getRepo() || $ref !== $stack->getRef()) {
            // another repository or ref is another thing for the server to approve; what was looked at before no longer counts
            $stack->setInspected(null);
            $stack->setDiagnosis(null);
        }
        $stack->change($name, $repo, $ref);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'stack.updated', $name, ['stackId' => $stack->getId(), 'repo' => $repo, 'ref' => $ref], $stack->getEnvironment()->getSubscription());

        return $this->json($this->views->view($stack));
    }

    /** The decisions: limits per service, volume sizes, the one routed service and port, egress hosts, build hosts. A changed route is applied to the domains at once. */
    #[Op('PUT', '/stacks/{stackId}/config', 'updateStackConfig', 'stack.manage')]
    public function config(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $before = $stack->getConfig()['route'] ?? null;
        $stack->setConfig(StackConfigs::apply($stack, Body::from($request)->all()));
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'stack.config_changed', $stack->getName(), ['stackId' => $stack->getId()], $stack->getEnvironment()->getSubscription());
        if (($stack->getConfig()['route'] ?? null) !== $before && $stack->getCurrentRevisionId() !== null) {
            $this->jobs->enqueue('stacks.route', $user, $stack->getName(), ['stackId' => $stack->getId()], $stack, ['type' => 'stack', 'id' => $stack->getId()]);
        }

        return $this->json($this->views->view($stack));
    }

    #[Op('DELETE', '/stacks/{stackId}', 'deleteStack', 'stack.manage')]
    public function delete(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $purge = $body->optionalBool('purgeData') ?? false;
        $purge && $body->confirmed() && $body->optionalString('confirmName') !== $stack->getName() && throw new ProblemException(422, 'stack.confirm_name', ['field' => 'confirmName']);
        $steps = [['plan.stack_delete', ['stack' => $stack->getName()]], $purge ? ['plan.stack_delete_purge', ['stack' => $stack->getName()]] : ['plan.stack_delete_keep', ['stack' => $stack->getName()]], 'plan.stack_delete_github'];

        return $this->planOrJob(
            $request,
            new Plan('stack.delete', $steps, true),
            fn () => $this->jobs->enqueue('stacks.delete', $user, $stack->getName(), ['stackId' => $stack->getId(), 'purgeData' => $purge], $stack, ['type' => 'stack', 'id' => $stack->getId()]),
        );
    }

    // --- deploy key and the server's approval -----------------------------------------------------------------------------------------------------------------

    #[Op('GET', '/stacks/{stackId}/key', 'getStackKey', 'stack.read')]
    public function key(string $stackId, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);

        return $this->json($this->keyView($stack, $this->keys->ensure($stack, $user->getEmail())));
    }

    #[Op('POST', '/stacks/{stackId}/key/rotate', 'rotateStackKey', 'stack.manage')]
    public function rotate(string $stackId, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $this->keys->ensure($stack, $user->getEmail());
        $this->keys->rotate($stack, $user->getEmail());

        return $this->json($this->keyView($stack, ['publicKey' => (string) $stack->getKeyPublic(), 'fingerprint' => (string) $stack->getKeyFingerprint()]));
    }

    #[Op('DELETE', '/stacks/{stackId}/key', 'deleteStackKey', 'stack.manage')]
    public function deleteKey(string $stackId, #[CurrentUser] User $user): Response
    {
        $stack = $this->stack($stackId);
        $stack->getCurrentRevisionId() === null || throw ProblemException::conflict('stack.key_in_use');
        $this->keys->delete($stack, $user->getEmail());

        return new Response(status: 204);
    }

    // --- looking at the ref ---------------------------------------------------------------------------------------------------------------------------------

    #[Op('POST', '/stacks/{stackId}/inspect', 'inspectStack', 'stack.manage')]
    public function inspect(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $stack->getKeyPublic() === null && throw ProblemException::conflict('stack.key_missing');
        $ref = Body::from($request)->optionalString('ref', 1, 255);
        StackRefs::concrete($stack->getRef(), $ref); // 422 when a pattern needs a concrete tag

        return $this->accepted($this->jobs->enqueue('stacks.inspect', $user, $stack->getName(), ['stackId' => $stack->getId()] + ($ref === null ? [] : ['ref' => $ref]), $stack, ['type' => 'stack', 'id' => $stack->getId()]));
    }

    // --- variables ------------------------------------------------------------------------------------------------------------------------------------------

    #[Op('GET', '/stacks/{stackId}/variables', 'listStackVariables', 'stack.read')]
    public function variables(string $stackId): JsonResponse
    {
        return $this->json($this->variablesView($this->stack($stackId)));
    }

    /** Sets and removes variables in one call. Values of secrets are never answered. */
    #[Op('PUT', '/stacks/{stackId}/variables', 'updateStackVariables', 'stack.manage')]
    public function setVariables(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $set = $body->optionalList('set', 0, 200) ?? [];
        $delete = $body->optionalList('delete', 0, 200) ?? [];
        $changed = 0;
        foreach ($set as $entry) {
            $e = Body::of(is_array($entry) ? $entry : throw ProblemException::invalid('set', 'object'));
            $changed += (int) $this->variables->set($stack, $e->string('service', 1, 31), $e->string('name', 1, 64), $e->has('value') ? $this->value($e) : null, $e->optionalBool('secret'));
        }
        foreach ($delete as $entry) {
            $e = Body::of(is_array($entry) ? $entry : throw ProblemException::invalid('delete', 'object'));
            $changed += (int) $this->variables->delete($stack, $e->string('service', 1, 31), $e->string('name', 1, 64));
        }
        $changed > 0 && $this->audit->record($user->getEmail(), 'stack.variables_changed', $stack->getName(), ['stackId' => $stack->getId(), 'changed' => $changed], $stack->getEnvironment()->getSubscription());

        return $this->json($this->variablesView($stack));
    }

    /** Takes a pasted `.env` block: each line becomes a variable of the service (names that look secret are marked secret). The answer names lines, never values. */
    #[Op('POST', '/stacks/{stackId}/variables/import', 'importStackVariables', 'stack.manage')]
    public function import(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $service = StackVariables::service($body->string('service', 1, 31));
        $text = $body->string('text', 1, 65536);
        $overwrite = $body->optionalBool('overwrite') ?? true;
        $secret = $body->optionalBool('secret'); // null = decide by the name
        $parsed = StackVariables::parseDotenv($text);
        $existing = array_column(array_filter($this->variables->list($stack), static fn (array $v): bool => $v['service'] === $service), 'name');
        $imported = 0;
        $updated = 0;
        $skipped = $parsed['skipped'];
        foreach ($parsed['items'] as $item) {
            if (in_array($item['name'], $existing, true)) {
                if (!$overwrite) {
                    $skipped[] = ['line' => 0, 'reason' => 'exists'];
                    continue;
                }
                ++$updated;
            } else {
                ++$imported;
            }
            $this->variables->set($stack, $service, $item['name'], $item['value'], $secret ?? StackVariables::looksSecret($item['name']));
        }
        $this->audit->record($user->getEmail(), 'stack.variables_imported', $stack->getName(), ['stackId' => $stack->getId(), 'service' => $service, 'imported' => $imported, 'updated' => $updated], $stack->getEnvironment()->getSubscription());

        return $this->json(['imported' => $imported, 'updated' => $updated, 'skipped' => $skipped] + ['variables' => $this->variablesView($stack)]);
    }

    // --- deploy, rollback, control -------------------------------------------------------------------------------------------------------------------------

    /** Plan, then confirm with the commit that was looked at: what runs is what the operator saw. */
    #[Op('POST', '/stacks/{stackId}/deploy', 'deployStack', 'stack.manage')]
    public function deploy(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $inspected = $stack->getInspected() ?? throw ProblemException::conflict('stack.not_inspected');
        ($inspected['violations'] ?? []) === [] && is_array($inspected['compose'] ?? null) || throw new ProblemException(409, 'stack.has_violations', ['rules' => implode(', ', array_unique(array_map(static fn (array $v): string => (string) ($v['rule'] ?? ''), $inspected['violations'] ?? [])))]);
        $stack->getKeyPublic() === null && throw ProblemException::conflict('stack.key_missing');
        $missing = $this->variables->missing($stack, $inspected['compose']);
        $missing === [] || throw new ProblemException(422, 'stack.variables_missing', ['variables' => implode(', ', $missing), 'count' => count($missing)]);
        $quota = $this->quota->compute($stack, $stack->getConfig()); // shown, not enforced here: nexusd limits every instance, the host decides what really fits
        $config = $stack->getConfig();
        $domains = $this->em->getRepository(Domain::class)->count(['stackId' => $stack->getId()]);

        $steps = [['plan.stack_deploy', ['stack' => $stack->getName(), 'commit' => substr((string) $inspected['commit'], 0, 12), 'services' => count($config['services'])]]];
        ($inspected['builds'] ?? []) === [] || $steps[] = ['plan.stack_build', ['services' => implode(', ', array_map(static fn (array $b): string => (string) $b['service'], $inspected['builds']))]];
        is_array($config['route'] ?? null) && $steps[] = ['plan.stack_route', ['service' => $config['route']['service'], 'port' => $config['route']['port'], 'domains' => $domains]];
        $stack->getCurrentRevisionId() === null || $steps[] = ['plan.stack_replace', ['stack' => $stack->getName()]];
        $over = array_keys(array_filter($quota, static fn (array $q): bool => $q['total'] > $q['max']));
        $over === [] || $steps[] = ['plan.stack_quota_over', ['resources' => implode(', ', $over)]];
        $steps[] = ['plan.stack_quota', ['cpu' => $quota['cpu']['total'], 'cpuMax' => $quota['cpu']['max'], 'memoryMB' => $quota['memoryMB']['total'], 'memoryMax' => $quota['memoryMB']['max'], 'diskGB' => $quota['diskGB']['total'], 'diskMax' => $quota['diskGB']['max']]];

        return $this->planOrJob($request, new Plan('stack.deploy', $steps), function () use ($stack, $body, $inspected, $user) {
            $body->string('commit', 40, 40) === $inspected['commit'] || throw ProblemException::conflict('stack.commit_changed');
            $this->busy($stack);
            $revision = $this->runner->newRevision($stack, $user->getEmail(), $inspected);

            return $this->jobs->enqueue('stacks.deploy', $user, $stack->getName(), ['stackId' => $stack->getId(), 'revisionId' => $revision->getId()], $stack, ['type' => 'stack', 'id' => $stack->getId()]);
        });
    }

    #[Op('GET', '/stacks/{stackId}/revisions', 'listStackRevisions', 'stack.read')]
    public function revisions(string $stackId): JsonResponse
    {
        $stack = $this->stack($stackId);

        return $this->json($this->views->revisionList($stack, $this->runner->revisions($stack), $this->runner->rollbackTargets($stack)));
    }

    #[Op('POST', '/stacks/{stackId}/revisions/{revisionId}/rollback', 'rollbackStack', 'stack.manage')]
    public function rollback(string $stackId, string $revisionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $target = $this->em->find(StackRevision::class, $revisionId);
        $target !== null && $target->getStack()->getId() === $stack->getId() || throw ProblemException::notFound('stackrevision.not_found');
        in_array($target->getId(), array_map(static fn (StackRevision $r): string => $r->getId(), $this->runner->rollbackTargets($stack)), true) || throw ProblemException::conflict('stack.revision_not_restorable');
        $steps = [['plan.stack_revision_rollback', ['stack' => $stack->getName(), 'number' => $target->getNumber(), 'commit' => substr($target->getCommit(), 0, 12)]], 'plan.stack_rollback_data'];

        return $this->planOrJob($request, new Plan('stack.rollback', $steps, true), function () use ($stack, $target, $user) {
            $this->busy($stack);
            $revision = $this->runner->rollbackRevision($stack, $target, $user->getEmail());

            return $this->jobs->enqueue('stacks.deploy', $user, $stack->getName(), ['stackId' => $stack->getId(), 'revisionId' => $revision->getId()], $stack, ['type' => 'stack', 'id' => $stack->getId()]);
        });
    }

    /** Start, stop or restart the whole stack or one Compose service. A restart of the whole stack applies changed variables. */
    #[Op('POST', '/stacks/{stackId}/control', 'controlStack', 'stack.manage')]
    public function control(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $action = $body->string('action', 1, 10);
        in_array($action, ['start', 'stop', 'restart'], true) || throw ProblemException::invalid('action', 'one of: start, stop, restart');
        $service = $body->optionalString('composeService', 1, 31);
        $service === null || array_key_exists($service, $stack->getConfig()['services']) || throw new ProblemException(422, 'stack.config_invalid', ['field' => 'composeService']);
        $stack->getCurrentRevisionId() === null && throw ProblemException::conflict('stack.not_deployed');
        $this->busy($stack);

        return $this->accepted($this->jobs->enqueue('stacks.control', $user, $stack->getName(), ['stackId' => $stack->getId(), 'action' => $action] + ($service === null ? [] : ['composeService' => $service]), $stack, ['type' => 'stack', 'id' => $stack->getId()]));
    }

    // --- state and logs -------------------------------------------------------------------------------------------------------------------------------------

    /** State of every Compose service (asks nexusd; an unreachable node is an answer, not an error). */
    #[Op('GET', '/stacks/{stackId}/status', 'getStackStatus', 'stack.read')]
    public function status(string $stackId): JsonResponse
    {
        $stack = $this->stack($stackId);
        if ($stack->getCurrentRevisionId() === null) {
            return $this->json(['state' => 'absent', 'health' => 'unknown', 'services' => [], 'reachable' => true]);
        }
        try {
            $r = $this->cells->call($stack->getEnvironment(), 'workload.status', ['service' => $stack->getWorkload()]);
        } catch (NexusdException $e) {
            if ($e->getMessage() === '' || $e->httpStatus === 404) {
                return $this->json(['state' => 'absent', 'health' => 'unknown', 'services' => [], 'reachable' => $e->httpStatus === 404]);
            }

            return $this->json(['state' => 'unknown', 'health' => 'unknown', 'services' => [], 'reachable' => false]);
        }

        return $this->json(['state' => (string) ($r['state'] ?? 'unknown'), 'health' => (string) ($r['health'] ?? 'unknown'), 'reachable' => true, 'services' => array_values(array_map(static fn (array $s): array => [
            'name' => (string) ($s['name'] ?? ''), 'state' => (string) ($s['state'] ?? 'unknown'), 'health' => (string) ($s['health'] ?? 'unknown'), 'restarts' => (int) ($s['restarts'] ?? 0),
        ], array_filter($r['services'] ?? [], 'is_array')))]);
    }

    /** Log of ONE Compose service (nexusd keeps one per instance; the output of an image is data: control sequences go, nothing is interpreted). */
    #[Op('GET', '/stacks/{stackId}/logs', 'getStackLogs', 'stack.read')]
    public function logs(string $stackId, Request $request): JsonResponse
    {
        $stack = $this->stack($stackId);
        $service = (string) $request->query->get('service', '');
        array_key_exists($service, $stack->getConfig()['services']) || throw ProblemException::invalid('service', 'a service of the stack');
        $lines = (int) $request->query->get('lines', 200);
        ($lines >= 1 && $lines <= 1000) || throw ProblemException::invalid('lines', 'integer 1-1000');
        $stack->getCurrentRevisionId() === null && throw ProblemException::conflict('stack.not_deployed');
        try {
            $result = $this->cells->call($stack->getEnvironment(), 'workload.logs', ['service' => $stack->getWorkload(), 'composeService' => $service, 'lines' => $lines]);
        } catch (NexusdException $e) {
            throw StackErrors::problem($e, $stack);
        }
        $items = array_values(array_map(static fn ($l): array => is_array($l) && is_string($l['text'] ?? null) ? ['text' => mb_substr(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u', '', $l['text']) ?? '', 0, 4000)] + $l : (array) $l, $result['lines'] ?? []));

        return $this->json(['items' => $items, 'truncated' => (bool) ($result['truncated'] ?? false)]);
    }

    // --- domains --------------------------------------------------------------------------------------------------------------------------------------------

    #[Op('GET', '/stacks/{stackId}/domains', 'listStackDomains', 'stack.read')]
    public function domains(string $stackId): JsonResponse
    {
        $stack = $this->stack($stackId);
        $items = array_map(fn (Domain $d): array => $d->toArray($this->dnsTarget->describe()), $this->em->getRepository(Domain::class)->findBy(['stackId' => $stack->getId()], ['hostname' => 'ASC']));

        return $this->json(['items' => $items, 'total' => count($items)]);
    }

    /** An own domain on the routed service of the stack: it needs the ownership proof (TXT record) like every domain, then the route follows. */
    #[Op('POST', '/stacks/{stackId}/domains', 'createStackDomain', 'stack.manage')]
    public function addDomain(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $hostname = $this->hostnames->normalizeForUser(Body::from($request)->string('hostname', 1, 253));
        $this->renamer->assertFree($hostname);
        $this->usage->assertRoom($stack->getEnvironment(), 'maxDomains');
        $domain = new Domain($stack->getEnvironment(), $hostname);
        $domain->routeToStack($stack->getId());
        $this->zones->link($domain);
        $this->em->persist($domain);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'domain.stack_added', $hostname, ['stackId' => $stack->getId(), 'domainId' => $domain->getId()], $stack->getEnvironment()->getSubscription());

        return $this->json($domain->toArray($this->dnsTarget->describe()), 201);
    }

    /** A temporary address below a server domain (ADR-0019): no proof needed, routed at once when the stack runs. */
    #[Op('POST', '/stacks/{stackId}/temporary-addresses', 'issueStackTemporaryAddress', 'stack.manage')]
    public function temporaryAddress(string $stackId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $stack = $this->stack($stackId);
        $body = Body::from($request);
        $expires = null;
        if (($raw = $body->optionalString('expiresAt', 1, 40)) !== null) {
            try {
                $expires = new \DateTimeImmutable($raw);
            } catch (\Exception) {
                throw ProblemException::invalid('expiresAt', 'RFC 3339 time');
            }
        }
        $domain = $this->addresses->issueForStack($stack, $body->optionalString('serverDomainId', 1, 26), $body->optionalString('label', 1, 80), $expires, $user);
        $this->audit->record($user->getEmail(), 'domain.temporary_issued', $domain->getHostname(), ['domainId' => $domain->getId(), 'stackId' => $stack->getId()], $stack->getEnvironment()->getSubscription());

        return $this->json($domain->toArray($this->dnsTarget->describe()), 201);
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------------

    private function stack(string $stackId): Stack
    {
        $stack = $this->access->load(Stack::class, $stackId);
        in_array($stack->getStatus(), ['deleting'], true) && throw ProblemException::conflict('stack.deleting');

        return $stack;
    }

    /** One job at a time per stack: a running deploy is not started a second time */
    private function busy(Stack $stack): void
    {
        $stack->getStatus() === 'deploying' && throw ProblemException::conflict('stack.busy');
    }

    private function value(Body $e): string
    {
        $v = $e->all()['value'] ?? null;

        return is_string($v) ? $v : throw ProblemException::invalid('value', 'string');
    }

    /** @param array{publicKey: string, fingerprint: string} $key @return array<string, mixed> */
    private function keyView(Stack $stack, array $key): array
    {
        preg_match('#github\.com/([^/]+/[^/]+?)\.git$#', $stack->getRepo(), $m);
        $pending = $stack->getConfig()['pendingKey'] ?? null;

        return $key + [
            'repo' => $stack->getRepo(), 'ref' => $stack->getRef(), 'hostKeyFingerprint' => StackKeys::HOST_KEY,
            'githubUrl' => isset($m[1]) ? 'https://github.com/'.$m[1].'/settings/keys/new' : null,
            'pending' => is_array($pending) ? $pending : null, 'approval' => $this->keys->approval($stack),
        ];
    }

    /** @return array<string, mixed> */
    private function variablesView(Stack $stack): array
    {
        $compose = $stack->getInspected()['compose'] ?? null;
        $items = $this->variables->list($stack);
        $have = [];
        foreach ($items as $v) {
            $have[$v['service'].'.'.$v['name']] = true;
        }
        $required = array_map(static fn (array $r): array => $r + ['set' => isset($have[$r['service'].'.'.$r['name']])], StackModel::required($compose));
        $services = StackModel::serviceNames($compose) ?: array_keys($stack->getConfig()['services']);

        return ['items' => $items, 'required' => $required, 'services' => $services, 'dirty' => $stack->isEnvDirty(), 'version' => $stack->getVariablesVersion(), 'missing' => array_values(array_map(static fn (array $r): string => $r['service'].'.'.$r['name'], array_filter($required, static fn (array $r): bool => !$r['set'])))];
    }
}
