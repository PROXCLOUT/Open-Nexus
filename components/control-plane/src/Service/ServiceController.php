<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Billing\StoreBilling;
use App\Store\StoreEntitlements;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\EnvVar;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Environment;
use App\Api\Filters;
use App\Project\Environments;
use App\Security\Visibility;
use App\Entity\User;
use App\Hosting\Php\PhpPolicy;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Security\Access;
use App\Store\Stack\StackInstaller;
use App\Store\StoreCatalog;
use App\Store\LocalStore;
use App\Store\StoreUpdates;
use App\Store\TemplateRuns;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ServiceController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly ServiceCreator $creator,
        private readonly EnvStore $env,
        private readonly Cells $cells,
        private readonly JobQueue $jobs,
        private readonly PhpPolicy $phpPolicy,
        private readonly StoreCatalog $store,
        private readonly StoreEntitlements $entitlements,
        private readonly StoreBilling $storeBilling,
        private readonly StackInstaller $stacks,
        private readonly StoreUpdates $storeUpdates,
        private readonly LocalStore $local,
        private readonly TemplateRuns $templateRuns,
        private readonly ImageService $images,
        private readonly PrivateGit $privateGit,
    ) {
    }

    #[Op('GET', '/services', 'listServices', 'service.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::environments($this->em->createQueryBuilder()->select('s')->from(Service::class, 's')->join('s.environment', 'e'), 'e', $user);
        Filters::apply($qb, $request, Filters::scope('e') + ['kind' => 's.kind', 'status' => 's.status']);

        return $this->json(Page::from($request)->query($qb, 's', ['s.name'], ['name' => 's.name', 'kind' => 's.kind', 'status' => 's.status', 'createdAt' => 's.createdAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/environments/{environmentId}/services', 'createService', 'service.manage')]
    public function create(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $body = Body::from($request);

        return $this->createFrom($environment, $body->string('name', 2, 41), $body, $user);
    }

    /**
     * The guided migration of a template service whose update cannot run in place (the stack changed, no `update` script): the newest published version
     * is installed NEXT TO the old service (name, inputs and the secrets the old one holds are taken over unless typed again), the old one stays until the
     * operator or customer deletes it (the new service shows `replaces`, the old one `storeUpdate.replacedBy`). Plan then confirm, like the install.
     */
    #[Op('POST', '/services/{serviceId}/store-reinstall', 'reinstallStoreService', 'service.manage')]
    public function reinstall(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $old = $this->access->load(Service::class, $serviceId);
        $info = $this->storeUpdates->info($old) ?? throw ProblemException::conflict('store.not_updatable');
        $info['updateAvailable'] === true || throw ProblemException::conflict('store.up_to_date');
        $info['replacedBy'] === null || throw ProblemException::conflict('store.already_reinstalled', ['name' => $info['replacedBy']['name']]);
        $environment = $old->getEnvironment();
        Environments::assertUsable($environment);
        $body = Body::from($request);
        $taken = array_flip(array_map(static fn (Service $s) => $s->getName(), $this->em->getRepository(Service::class)->findBy(['environment' => $environment])));
        $name = $body->optionalString('name', 2, 41) ?? $this->freeName($taken, $old->getName());

        $this->store->template((string) $info['itemId']) ?? throw ProblemException::notFound('catalog.not_found');
        // what the old service holds is the default of the new one (plain inputs and stored secrets, hidden inputs from the new version); typed values win
        $fields = $this->local->version((string) $info['itemId'], (string) $info['latestVersion'])->getContent()['inputs'];
        $values = [];
        foreach ($this->templateRuns->resolve($old, $fields, $body->optionalObject('inputs') ?? []) as $key => $row) {
            $type = array_column($fields, 'type', 'key')[$key] ?? 'text';
            $values[$key] = match ($type) {
                'bool' => $row['v'] === 'true' || $row['v'] === '1',
                'number' => (int) $row['v'],
                default => $row['v'],
            };
        }
        $catalog = ['catalogId' => $info['itemId'], 'inputs' => $values] + ($body->optionalObject('catalog') ?? []);
        $create = Body::of(['name' => $name, 'kind' => 'catalog', 'confirm' => $body->confirmed(), 'catalog' => $catalog]);
        $extra = [['plan.store_reinstall_keep_old', ['name' => $old->getName(), 'new' => $name, 'from' => $info['installedVersion'], 'to' => $info['latestVersion']]]];
        $after = [['plan.store_reinstall_then_delete', ['name' => $old->getName()]]];

        return $this->createFrom($environment, $name, $create, $user, $extra, $after, ['serviceId' => $old->getId(), 'name' => $old->getName(), 'version' => $info['installedVersion']]);
    }

    /** @param array<string, int> $taken */
    private function freeName(array $taken, string $base): string
    {
        for ($n = 2; $n < 100; ++$n) {
            $candidate = rtrim(substr($base, 0, 41 - strlen((string) $n) - 1), '-').'-'.$n;
            if (!isset($taken[$candidate])) {
                return $candidate;
            }
        }

        throw ProblemException::conflict('service.exists');
    }

    /**
     * The create flow shared by `createService` and the guided migration: parse, entitlements and price, stack plan, then confirm.
     *
     * @param list<array{string, array<string, scalar|null>}> $before steps put before the plan of the install (migration)
     * @param list<array{string, array<string, scalar|null>}> $after  steps put after it
     * @param array<string, string>|null                      $replaces the service this one replaces (migration): recorded as `spec.replaces`; a migration always answers a plan first
     */
    private function createFrom(Environment $environment, string $name, Body $body, User $user, array $before = [], array $after = [], ?array $replaces = null): JsonResponse
    {
        $parsed = $this->phpPolicy->onCreate($environment, ServiceSpec::parse($body, $name, $this->store->template(...)), $body->optionalObject('website') ?? []);
        $replaces === null || $parsed['spec']['replaces'] = $replaces;
        $this->privateGit->assertConfigurable($environment, $parsed['spec']); // a private repository needs the admin setting and the switch (ADR-0031)

        $entity = $parsed['kind'] === 'catalog' ? $this->store->entity((string) ($parsed['spec']['catalogId'] ?? '')) : null;
        $due = $entity === null ? null : $this->entitlements->due($entity, $environment->getSubscription(), $user);
        // a template with a stack (ADR-0018, addendum): database and website are created with it; the plan lists every service, limits are checked before anything is created
        $template = $parsed['kind'] === 'catalog' ? $this->store->template((string) $parsed['spec']['catalogId']) : null;
        $stack = $template['stack'] ?? null;
        // a template declares what it needs (`resources.memoryMB`): refuse before anything is created or charged when the cell is smaller
        $need = ($template['source']['type'] ?? '') === 'image' ? 0 : (int) ($template['minResources']['memoryMB'] ?? 0); // an image service has its own instance and limits, checked in `ImageService`
        $have = $environment->cellLimits()['memoryMB'];
        $need > $have && throw ProblemException::conflict('service.resources_insufficient', ['resource' => 'memoryMB', 'need' => $need, 'have' => $have]);
        $prepared = null;
        if ($stack !== null) {
            $this->em->getRepository(Service::class)->findOneBy(['environment' => $environment, 'name' => $name]) !== null && throw ProblemException::conflict('service.exists');
            $reuse = Body::of($body->optionalObject('catalog') ?? [])->optionalObject('stack')['reuseDatabaseId'] ?? null;
            $prepared = $this->stacks->prepare($environment, $name, $parsed, $stack, is_string($reuse) && $reuse !== '' ? $reuse : null);
        }
        // a container service (ADR-0028): tier, registry allowlist and quota are checked before anything is created; the plan lists image, limits, volumes, ports and egress
        $imagePlan = isset($parsed['spec']['image']) ? $this->images->check($environment, $parsed['spec']['image']) : null;
        $start = fn (): Job => $prepared === null ? $this->creator->create($environment, $name, $parsed, $user) : $this->stacks->start($environment, $prepared, $user);
        $planSteps = fn (): array => [...$before, ...($prepared['plan'] ?? ($replaces === null ? [] : [['plan.store_reinstall_script', ['name' => $name]]])), ...($imagePlan ?? []), ...$after];
        if ($due !== null) { // a paid local template that is not free for this subscription: price in the plan, charged on confirm
            $this->storeBilling->assertCollectable($due, $environment->getSubscription());
            if (!$body->confirmed()) {
                return $this->json((new Plan('service.create', [...$planSteps(), StoreEntitlements::chargeStep($entity->getName(), $due)]))->toArray());
            }
            $charge = $this->storeBilling->charge($entity, $environment->getSubscription(), $due, 'service', $user->getEmail());
            try {
                $job = $start();
            } catch (\Throwable $e) { // limit reached, name taken: nothing was installed, so nothing is paid
                $this->storeBilling->release($charge, $user->getEmail());

                throw $e;
            }
            $this->storeBilling->attach($charge, (string) $job->getPayload()['serviceId']);
            $this->em->refresh($job);
            $job->getStatus() === 'failed' && $this->storeBilling->releaseFor('service', (string) $job->getPayload()['serviceId'], $user->getEmail()); // failed before the charge was attached

            return $this->accepted($job);
        }
        if (($prepared !== null || $replaces !== null || $imagePlan !== null) && !$body->confirmed()) {
            return $this->json((new Plan('service.create', $planSteps()))->toArray());
        }

        return $this->accepted($start());
    }

    #[Op('GET', '/services/{serviceId}', 'getService', 'service.read')]
    public function show(string $serviceId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Service::class, $serviceId)));
    }

    #[Op('PATCH', '/services/{serviceId}', 'updateService', 'service.manage')]
    public function update(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $body = Body::from($request);
        $body->has('kind') && $body->string('kind') !== $service->getKind() && throw ProblemException::invalid('kind', 'immutable');
        $spec = ServiceSpec::update($service, $body, $this->store->template(...));
        if ($spec !== $service->getSpec()) {
            $this->privateGit->assertConfigurable($service->getEnvironment(), $spec, $service->getSpec());
            if ($service->getKind() === 'website' && isset($spec['php'])) {
                // the same rules as `PUT /services/{id}/php`: enabled versions, locks of the plan, limits of the cell
                $this->phpPolicy->assertChange($service, RuntimeSpecs::phpFilled($service->getSpec()['php'] ?? []), $spec['php'], $user->operatorCan('php.system.manage'));
            }
            $service->setSpec($spec);
            $service->markPendingRedeploy();
        }
        $this->em->flush();

        return $this->json($this->view($service));
    }

    #[Op('DELETE', '/services/{serviceId}', 'deleteService', 'service.manage')]
    public function delete(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        // `deleting` blocks only while a delete job is still on its way: a failed one (e.g. nexusd's destructive rate limit) can be issued again
        $service->getStatus() === 'deleting' && $this->deleteInFlight($service) && throw ProblemException::conflict('service.not_running');
        Environments::assertUsable($service->getEnvironment());

        // the template service of a stack: the plan names its website and database; they stay unless `deleteMembers: true` (a reused database is never deleted)
        $members = $service->getKind() === 'catalog' ? array_values(array_filter($this->stackMembers($service), static fn (array $m) => $m['owned'])) : [];
        $withMembers = $members !== [] && Body::from($request)->optionalBool('deleteMembers') === true;
        $steps = ['plan.backup_before', ['plan.delete_service', ['name' => $service->getName()]]];
        foreach ($members as $m) {
            // the Node.js app of a stack always goes with the service that built its code (`ServiceJobs::remove`); website and database stay unless asked
            $steps[] = $withMembers || $m['kind'] === 'app' ? ['plan.delete_service', ['name' => $m['name']]] : ['plan.stack_member_kept', ['name' => $m['name']]];
        }

        return $this->planOrJob(
            $request,
            new Plan('service.delete', $steps, true),
            function () use ($service, $user, $members, $withMembers) {
                if ($withMembers) {
                    foreach ($members as $m) {
                        $member = $this->em->find(Service::class, $m['id']);
                        if ($member !== null && $member->getKind() !== 'app' && $member->getStatus() !== 'deleting') {
                            $member->setStatus('deleting');
                            $this->em->flush();
                            $this->job('service.delete', $user, $member);
                        }
                    }
                }
                $service->setStatus('deleting');
                $this->em->flush();

                return $this->job('service.delete', $user, $service);
            },
        );
    }

    #[Op('POST', '/services/{serviceId}/start', 'startService', 'service.control')]
    public function start(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->control($serviceId, 'service.start', $user);
    }

    #[Op('POST', '/services/{serviceId}/stop', 'stopService', 'service.control')]
    public function stop(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->control($serviceId, 'service.stop', $user);
    }

    #[Op('POST', '/services/{serviceId}/restart', 'restartService', 'service.control')]
    public function restart(string $serviceId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->control($serviceId, 'service.restart', $user);
    }

    /** Live probe via `workload.status`; an unreachable node is reported as `unknown`, not as an error. */
    #[Op('GET', '/services/{serviceId}/health', 'getServiceHealth', 'service.read')]
    public function health(string $serviceId): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        if ($service->getEnvironment()->isActive() && !in_array($service->getStatus(), ['provisioning', 'deleting'], true)) {
            $service->recordHealth($this->probe($service));
            $this->em->flush();
        }

        return $this->json($service->healthArray());
    }

    #[Op('GET', '/services/{serviceId}/logs', 'getServiceLogs', 'service.logs')]
    public function logs(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        if (in_array($service->getStatus(), ['provisioning', 'deleting'], true) || $service->getEnvironment()->getStatus() === 'provisioning') {
            throw ProblemException::conflict('service.not_running');
        }
        in_array($service->getEnvironment()->getStatus(), ['pending_deletion', 'deleting'], true) && throw Environments::notReady($service->getEnvironment()); // the cell is only waiting for the purge
        $lines = (int) $request->query->get('lines', 200);
        ($lines >= 1 && $lines <= 1000) || throw ProblemException::invalid('lines', 'integer 1-1000');
        if ($service->isScriptTemplate()) {
            return $this->json(['items' => $this->scriptLog($service, $lines), 'truncated' => false]);
        }
        $args = ['lines' => $lines];
        if (is_string($since = $request->query->get('since'))) {
            try {
                $args['since'] = (new \DateTimeImmutable($since))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            } catch (\Exception) {
                throw ProblemException::invalid('since', 'RFC 3339 time');
            }
        }

        $result = $this->cells->call($service, 'workload.logs', $args);
        $items = $result['lines'] ?? [];
        if ($service->isImageService()) { // the output of a foreign image is data: nexusd already strips control sequences and cuts lines, this is the second hand (no ESC, no markup is ever interpreted)
            $items = array_map(static fn ($l) => is_array($l) && is_string($l['text'] ?? null) ? ['text' => mb_substr(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u', '', $l['text']) ?? '', 0, 4000)] + $l : $l, $items);
        }
        if (!$this->access->can('service.manage', $service)) {
            // one-time setup keys of installed programs (Lodestone: "First time setup key") let whoever reads them first claim the
            // owner account: only roles that may manage the service see them (security review 2026-12-03, M1)
            $items = array_map(static fn ($l) => is_array($l) && is_string($l['text'] ?? null) ? ['text' => SetupKeys::mask($l['text'])] + $l : $l, $items);
        }

        return $this->json(['items' => $items, 'truncated' => count($result['lines'] ?? []) >= $lines]);
    }

    #[Op('GET', '/services/{serviceId}/env', 'listServiceEnv', 'service.env.read')]
    public function listEnv(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $qb = $this->em->createQueryBuilder()->select('e')->from(EnvVar::class, 'e')->where('e.service = :s')->setParameter('s', $service);

        return $this->json(Page::from($request)->query($qb, 'e', ['e.name'], ['key' => 'e.name'], 'key', static fn (EnvVar $e) => $e->toArray()));
    }

    #[Op('PATCH', '/services/{serviceId}/env', 'patchServiceEnv', 'service.env.write')]
    public function patchEnv(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $body = Body::from($request);
        $set = [];
        foreach ($body->optionalList('set', 0, 200) ?? [] as $i => $item) {
            $item = is_array($item) ? Body::of($item) : throw ProblemException::invalid("set.{$i}", 'object');
            $key = $item->string('key', 1, 128);
            preg_match(EnvStore::KEY_PATTERN, $key) === 1 || throw ProblemException::invalid("set.{$i}.key", EnvStore::KEY_PATTERN);
            $assigned = array_map(static fn ($c) => is_string($c) && preg_match('/^[a-z0-9][a-z0-9._-]{0,62}$/', $c) === 1 ? $c : throw ProblemException::invalid("set.{$i}.assignedTo", 'list of compose services'), $item->optionalList('assignedTo', 0, 50) ?? []);
            // N7: in a compose app nothing is shared by default, every variable names the compose services that get it
            ($service->getSpec()['build'] ?? null) === 'compose' && $assigned === [] && throw ProblemException::invalid("set.{$i}.assignedTo", 'required for compose apps');
            $set[] = ['key' => $key, 'value' => $item->string('value', 0, 8192), 'secret' => $item->optionalBool('secret') ?? false, 'assignedTo' => $assigned];
        }
        $unset = array_map(static fn ($k) => is_string($k) ? $k : throw ProblemException::invalid('unset', 'list of keys'), $body->optionalList('unset', 0, 200) ?? []);

        $changed = $this->env->patch($service, $set, $unset);

        return $this->json(['restartRequired' => $changed !== [], 'changed' => $changed]);
    }

    #[Op('POST', '/services/{serviceId}/database/rotate-password', 'rotateDatabasePassword', 'service.manage')]
    public function rotatePassword(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->isDatabase() || throw ProblemException::conflict('service.kind_invalid');
        Environments::assertUsable($service->getEnvironment());
        $connected = count(array_filter($this->em->getRepository(Service::class)->findBy(['environment' => $service->getEnvironment()]), static fn (Service $s) => !$s->isDatabase() && $s->getStatus() === 'online'));

        return $this->planOrJob(
            $request,
            new Plan('database.rotate_password', [['plan.rotate_db_password', ['name' => $service->getName()]], ['plan.restart_connected_services', ['count' => $connected]]]),
            fn () => $this->job('database.rotate_password', $user, $service),
        );
    }

    private function control(string $serviceId, string $type, User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        Environments::assertUsable($service->getEnvironment());
        in_array($service->getStatus(), ['provisioning', 'deleting'], true) && throw ProblemException::conflict('service.not_running');
        // a local store template runs no workload: start/stop/restart would reach nexusd as service.not_found (restart only applies a changed environment)
        $service->isScriptTemplate() && !($type === 'service.restart' && $service->isEnvDirty()) && throw ProblemException::conflict('service.no_workload');
        $type === 'service.start' && $this->env->missing($service) !== [] && throw ProblemException::conflict('service.secret_missing');

        return $this->accepted($this->job($type, $user, $service));
    }

    /**
     * A service from a local store template has no workload, so there is no workload log: show the output of its last failed
     * install/deploy job, or say that there is nothing to show (never `service.not_found`).
     *
     * @return list<array{time: string, stream: string, text: string}>
     */
    private function scriptLog(Service $service, int $lines): array
    {
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => ['service.create', 'service.deploy']], ['createdAt' => 'DESC'], 50) as $job) {
            $output = $job->getErrorParams()['output'] ?? null;
            if (($job->getPayload()['serviceId'] ?? null) === $service->getId() && $job->getStatus() === 'failed' && is_string($output) && $output !== '') {
                $time = ($job->getFinishedAt() ?? $job->getCreatedAt())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

                return array_map(static fn (string $l) => ['time' => $time, 'stream' => 'stderr', 'text' => $l], array_slice(preg_split('/\R/', rtrim($output)) ?: [], -$lines));
            }
        }

        return [['time' => gmdate('Y-m-d\TH:i:s\Z'), 'stream' => 'system', 'text' => 'service.no_workload']];
    }

    private function deleteInFlight(Service $service): bool
    {
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'service.delete'], ['createdAt' => 'DESC'], 50) as $job) {
            if (!$job->isFinished() && ($job->getPayload()['serviceId'] ?? null) === $service->getId()) {
                return true;
            }
        }

        return false;
    }

    private function job(string $type, User $user, Service $service): Job
    {
        return $this->jobs->enqueue($type, $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['serviceId' => $service->getId()], $service, ['type' => 'service', 'id' => $service->getId()]);
    }

    /** @return array<string, mixed>|null null = nexusd did not answer */
    private function probe(Service $service): ?array
    {
        if ($service->isScriptTemplate()) {
            return null;
        }
        try {
            $status = $this->cells->call($service, 'workload.status');
        } catch (NexusdException) {
            return null;
        }
        $health = $status['health'] ?? 'unknown';
        $state = $status['state'] ?? null;

        return [
            'status' => $health === 'healthy' ? 'healthy' : ($health === 'unhealthy' || $state === 'failed' ? 'unhealthy' : 'unknown'),
            'state' => $state,
            'restarts' => $status['restarts'] ?? null,
            'checks' => [['name' => 'workload', 'ok' => $health === 'healthy', 'detail' => (string) $state]],
        ];
    }

    /** @return array<string, mixed> */
    private function view(Service $service): array
    {
        [$url, $kind, $internal] = $this->address($service);

        $view = $service->toArray($this->access->permissions($service, ['service.']), $url, $kind, $internal, $this->stackOf($service));
        ($update = $this->storeUpdates->info($service)) === null || $view['storeUpdate'] = $update; // installed template: newer version, blocked reason, last failure

        return $view;
    }

    /**
     * Stack membership (ADR-0018, stack addendum): the template service is the `app` and lists its website and database; a website or
     * database created with it points back. Members the customer deleted meanwhile are left out. Null for every other service.
     *
     * @return array{role: string, appServiceId: string, members: list<array{id: string, name: string, kind: string, role: string, owned: bool}>}|null
     */
    private function stackOf(Service $service): ?array
    {
        $parentId = $service->getStackParentId();
        if ($parentId !== null) {
            return ['role' => $service->getKind() === 'database' ? 'database' : 'website', 'appServiceId' => $parentId, 'members' => []]; // the web member is a website or the Node.js app of the stack: one role for the UI
        }
        $link = $service->getKind() === 'catalog' ? ($service->getSpec()['stack'] ?? null) : null;
        if (!is_array($link)) {
            return null;
        }

        return ['role' => 'app', 'appServiceId' => $service->getId(), 'members' => $this->stackMembers($service)];
    }

    /** @return list<array{id: string, name: string, kind: string, role: string, owned: bool}> */
    private function stackMembers(Service $app): array
    {
        $link = $app->getSpec()['stack'] ?? [];
        $members = [];
        foreach (['websiteId' => 'website', 'databaseId' => 'database'] as $key => $role) {
            $member = is_string($link[$key] ?? null) ? $this->em->find(Service::class, $link[$key]) : null;
            if ($member !== null && $member->getEnvironment()->getId() === $app->getEnvironment()->getId() && $member->getStatus() !== 'deleting') {
                $members[] = ['id' => $member->getId(), 'name' => $member->getName(), 'kind' => $member->getKind(), 'role' => $role, 'owned' => $member->getStackParentId() === $app->getId()];
            }
        }

        return $members;
    }

    /**
     * The address of a service: an own (verified) domain wins over a temporary address, that over the platform address. The platform
     * address stays visible to operators as `internalUrl` once a better one exists.
     *
     * @return array{0: ?string, 1: string, 2: ?string} url, urlKind (custom|temporary|platform), internalUrl
     */
    private function address(Service $service): array
    {
        $domains = array_values(array_filter($this->em->getRepository(Domain::class)->findBy(['service' => $service], ['createdAt' => 'ASC']), static fn (Domain $d) => $d->isVerified()));
        $rank = static fn (Domain $d): int => match ($d->kind()) { 'custom' => 0, 'temporary' => 1, default => 2 };
        usort($domains, static fn (Domain $a, Domain $b) => $rank($a) <=> $rank($b));
        if ($domains === []) {
            return [null, 'platform', null];
        }
        $kind = $domains[0]->kind();
        $platform = array_values(array_filter($domains, static fn (Domain $d) => $d->kind() === 'platform'))[0] ?? null;
        $internal = $kind !== 'platform' && $platform !== null && $this->access->can('node.manage') ? 'https://'.$platform->getHostname() : null;

        return ['https://'.$domains[0]->getHostname(), $kind, $internal];
    }
}
