<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\StoreItem;
use App\Entity\StoreItemVersion;
use App\Entity\User;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * "Store verwalten" (operators, ADR-0018): own entries with versions and install scripts. The customer Store (`GET /store`) shows
 * the published ones; the scripts run only in the target cell (`StoreScripts`).
 */
final class StoreAdminController extends ApiController
{
    private const OPERATOR = ['store.read', 'store.manage'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LocalStore $local,
        private readonly ScriptChecker $checker,
        private readonly StoreScripts $scripts,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly StoreEntitlements $entitlements,
        private readonly StoreBundle $bundles,
    ) {
    }

    #[Op('GET', '/system/store/items', 'listStoreItems', 'store.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = Filters::apply($this->em->createQueryBuilder()->select('i')->from(StoreItem::class, 'i'), $request, ['status' => 'i.status', 'category' => 'i.category']);

        return $this->json(Page::from($request)->query($qb, 'i', ['i.name', 'i.id'], ['name' => 'i.name', 'updatedAt' => 'i.updatedAt', 'status' => 'i.status'], 'name', fn (StoreItem $i) => $this->local->adminView($i, self::OPERATOR)));
    }

    #[Op('POST', '/system/store/items', 'createStoreItem', 'store.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $slug = $b->string('slug', 2, 61);
        preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $slug) === 1 || throw ProblemException::invalid('slug', 'lower case letters, digits and dashes');
        $this->em->find(StoreItem::class, 'local.'.$slug) === null && Store::find('local.'.$slug) === null || throw ProblemException::conflict('storeitem.id_exists');
        $content = LocalStore::merge(LocalStore::defaults(), $this->local->parseContent($b));
        $kind = $this->local->parseKind($b);
        $this->local->assertKindWithContent($kind, $content);
        $this->local->assertImageOperator($user, $content);
        $findings = $this->local->assertValid($content);
        $item = new StoreItem(
            $slug, $b->string('name', 1, 80), $b->optionalString('description', 0, 8000), $this->icon($b), $this->category($b) ?? 'other',
            $b->has('visibility') ? $this->local->parseVisibility($b) : ['mode' => 'operators', 'planIds' => []], '1.0.0', $user->getEmail(), $kind,
        );
        $b->has('pricing') && $item->setPricing($this->entitlements->parse($b));
        $this->em->persist($item);
        $this->em->persist(new StoreItemVersion($item->getId(), '1.0.0', $content, $b->optionalString('changelog', 0, 2000), $user->getEmail()));
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'store.item.created', $item->getId(), ['name' => $item->getName(), 'version' => '1.0.0']);

        return $this->json($this->detail($item, $findings), 201);
    }

    #[Op('GET', '/system/store/items/{storeItemId}/export', 'exportStoreItem', 'store.read')]
    public function export(string $storeItemId, Request $request, #[CurrentUser] User $user): Response
    {
        $item = $this->item($storeItemId);
        $bundle = $this->bundles->export($item, $request->query->getString('version', 'head'));
        $this->audit->recordIds($user->getEmail(), 'store.item.exported', $item->getId(), ['version' => $bundle['source']['version']]);

        return new Response(StoreExportCommand::encode($bundle), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.StoreBundle::fileName($bundle).'"', 'Cache-Control' => 'no-store',
        ]);
    }

    #[Op('POST', '/system/store/items/import', 'importStoreItem', 'store.manage')]
    public function import(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        strlen($request->getContent()) <= StoreBundle::MAX_BYTES || throw new ProblemException(413, 'storeitem.bundle_too_large');
        $b = Body::from($request);
        $bundle = $this->bundles->check(array_diff_key($b->all(), array_flip(['mode', 'newId', 'dryRun'])));
        $this->local->assertImageOperator($user, ['source' => is_array($bundle['item']['source'] ?? null) ? $bundle['item']['source'] : []]);
        $newId = $b->optionalString('newId', 1, 61);
        if ($b->all()['dryRun'] ?? false) {
            return $this->json($this->bundles->preview($bundle, $newId));
        }
        $exists = $this->local->entity($newId === null ? $bundle['source']['id'] : $this->bundles->targetId($newId)) !== null;
        $mode = $b->optionalString('mode', 1, 10) ?? ($exists ? throw ProblemException::conflict('storeitem.id_exists') : 'new');
        $result = $this->bundles->import($bundle, $mode, $newId === null ? null : $this->bundles->targetId($newId), $user);

        return $this->json($this->detail($result['item'], $this->checker->check($this->local->head($result['item'])->getContent()['scripts'], $this->local->head($result['item'])->getContent()['egress'])) + ['created' => $result['created'], 'versionCreated' => $result['versionCreated']], $result['created'] ? 201 : 200);
    }

    #[Op('GET', '/system/store/items/{storeItemId}', 'getStoreItemAdmin', 'store.read')]
    public function show(string $storeItemId): JsonResponse
    {
        $item = $this->item($storeItemId);

        return $this->json($this->detail($item, $this->checker->check($this->local->head($item)->getContent()['scripts'], $this->local->head($item)->getContent()['egress'])));
    }

    #[Op('PATCH', '/system/store/items/{storeItemId}', 'updateStoreItem', 'store.manage')]
    public function update(string $storeItemId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->item($storeItemId);
        $b = Body::from($request);
        $changes = $this->local->parseContent($b);
        $head = $this->local->head($item);
        $merged = LocalStore::merge($head->getContent(), $changes);
        $kind = $this->local->parseKind($b, $item->getKind());
        $this->local->assertKindWithContent($kind, $merged);
        $this->local->assertImageOperator($user, $merged);
        $findings = $this->local->assertValid($merged);
        $name = $b->optionalString('name', 1, 80);
        $category = $this->category($b);
        $item->describe(
            $name, $b->has('description'), $b->optionalString('description', 0, 8000), $b->has('icon'), $this->icon($b), $category,
            $b->has('visibility') ? $this->local->parseVisibility($b) : null, $b->has('kind') ? $kind : null,
        );
        $b->has('pricing') && $item->setPricing($this->entitlements->parse($b, $item->getPricing()));
        $created = $this->local->applyContent($item, $changes, $b->optionalString('changelog', 0, 2000), $b->has('changelog'), $b->optionalString('version', 1, 40), $user);
        $this->em->flush();
        $fields = array_keys(array_diff_key($b->all(), ['version' => 1]));
        $this->audit->recordIds($user->getEmail(), 'store.item.updated', $item->getId(), ['fields' => implode(',', $fields), 'version' => $item->getHeadVersion(), 'version_created' => $created ? 'true' : 'false']);

        return $this->json($this->detail($item, $findings) + ['versionCreated' => $created]);
    }

    #[Op('DELETE', '/system/store/items/{storeItemId}', 'deleteStoreItem', 'store.manage')]
    public function delete(string $storeItemId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->item($storeItemId);
        $installations = $this->local->installationCount($item->getId());
        $installations > 0 && throw ProblemException::conflict('storeitem.in_use', ['installations' => $installations]);

        return $this->planOrJob(
            $request,
            new Plan('store.item.delete', [['plan.store_delete', ['name' => $item->getName(), 'versions' => count($this->local->versions($item))]]], true),
            fn () => $this->job('store.item_delete', $user, $item, ['itemId' => $item->getId()]),
        );
    }

    #[Op('POST', '/system/store/items/{storeItemId}/publish', 'publishStoreItem', 'store.manage')]
    public function publish(string $storeItemId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->item($storeItemId);
        $head = $this->local->head($item);
        $item->getStatus() !== 'disabled' && !$head->isSealed() || throw ProblemException::conflict('storeitem.invalid_state', ['status' => $item->getStatus()]);
        $content = $head->getContent();
        $findings = $this->local->assertValid($content);
        $this->local->assertPublishable($content);
        $content['source']['type'] === 'script' && ($content['scripts']['install'] ?? null) === null && throw new ProblemException(422, 'storeitem.script_invalid', ['phase' => 'install', 'rule' => 'store.finding.no_install_script']);
        $steps = [['plan.store_publish', ['name' => $item->getName(), 'version' => $head->getVersion()]]];
        if ($item->getPublishedVersion() !== null) {
            $before = $this->local->version($item, $item->getPublishedVersion())->getContent();
            $steps[] = ['plan.store_publish_diff', [
                'added_permissions' => implode(', ', array_diff($content['permissions'], $before['permissions'])), 'added_egress' => implode(', ', array_diff($content['egress'], $before['egress'])),
                'scripts_changed' => $before['scripts'] === $content['scripts'] ? 'false' : 'true',
            ]];
        }
        if ($content['source']['type'] === 'image') { // the operator sees what customers will be able to run before it is published
            $steps[] = ['plan.store_publish_image', ['image' => $content['source']['image']['name'], 'digest' => substr($content['source']['image']['digest'], 0, 19)]];
            ($content['source']['image']['trust'] ?? 'community') === 'community' && $steps[] = ['plan.store_publish_image_community', ['image' => $content['source']['image']['name']]];
            // BC-04: each server keeps its own list; the operator approves there (one command), the panel shows what is still missing
            $steps[] = ['plan.store_publish_image_approval', ['image' => $content['source']['image']['name'], 'digest' => substr($content['source']['image']['digest'], 0, 19)]];
        }
        $warnings = count(array_filter($findings, static fn (array $f) => $f['severity'] === 'warning'));
        $warnings > 0 && $steps[] = ['plan.store_publish_warnings', ['count' => $warnings]];

        return $this->planOrJob($request, new Plan('store.item.publish', $steps), fn () => $this->job('store.item_publish', $user, $item, ['itemId' => $item->getId(), 'version' => $head->getVersion()]));
    }

    #[Op('POST', '/system/store/items/{storeItemId}/disable', 'disableStoreItem', 'store.manage')]
    public function disable(string $storeItemId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->item($storeItemId);
        $item->getStatus() === 'published' || throw ProblemException::conflict('storeitem.invalid_state', ['status' => $item->getStatus()]);

        return $this->planOrJob(
            $request,
            new Plan('store.item.disable', [['plan.store_disable', ['name' => $item->getName()]], ['plan.store_disable_installations', ['count' => $this->local->installationCount($item->getId())]]]),
            fn () => $this->job('store.item_disable', $user, $item, ['itemId' => $item->getId()]),
        );
    }

    #[Op('POST', '/system/store/items/{storeItemId}/enable', 'enableStoreItem', 'store.manage')]
    public function enable(string $storeItemId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->item($storeItemId);
        $item->getStatus() === 'disabled' && $item->getPublishedVersion() !== null || throw ProblemException::conflict('storeitem.invalid_state', ['status' => $item->getStatus()]);

        return $this->planOrJob(
            $request,
            new Plan('store.item.enable', [['plan.store_enable', ['name' => $item->getName()]]]),
            fn () => $this->job('store.item_enable', $user, $item, ['itemId' => $item->getId()]),
        );
    }

    #[Op('GET', '/system/store/items/{storeItemId}/versions', 'listStoreItemVersions', 'store.read')]
    public function versions(string $storeItemId, Request $request): JsonResponse
    {
        $item = $this->item($storeItemId);
        $qb = $this->em->createQueryBuilder()->select('v')->from(StoreItemVersion::class, 'v')->where('v.itemId = :id')->setParameter('id', $item->getId());

        return $this->json(Page::from($request)->query($qb, 'v', ['v.version', 'v.changelog'], ['createdAt' => 'v.createdAt'], '-createdAt', fn (StoreItemVersion $v) => $this->local->versionSummary($v)));
    }

    #[Op('GET', '/system/store/items/{storeItemId}/versions/{version}', 'getStoreItemVersion', 'store.read')]
    public function version(string $storeItemId, string $version): JsonResponse
    {
        return $this->json($this->local->versionView($this->local->version($this->item($storeItemId), $version)));
    }

    #[Op('POST', '/system/store/items/{storeItemId}/versions/{version}/test-run', 'testRunStoreItem', 'store.manage')]
    public function testRun(string $storeItemId, string $version, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->item($storeItemId);
        $row = $this->local->version($item, $version);
        $b = Body::from($request);
        $environment = $this->em->find(Environment::class, $b->string('environmentId', 1, 26)) ?? throw ProblemException::invalid('environmentId', 'an environment');
        $environment->isActive() || throw ProblemException::conflict('environment.not_ready');
        $content = $row->getContent();
        array_filter($content['scripts']) !== [] || throw ProblemException::conflict('storeitem.invalid_state', ['status' => 'no_scripts']);
        $inputs = $this->scripts->resolveInputs($content['inputs'], $b->optionalObject('inputs') ?? []);

        return $this->accepted($this->jobs->enqueue(
            'store.item_test_run', $user, $item->getName(),
            ['itemId' => $item->getId(), 'version' => $version, 'environmentId' => $environment->getId(), 'inputs' => $this->scripts->pack($inputs)],
            null, ['type' => 'storeitem', 'id' => $item->getId()],
        ));
    }

    #[Op('GET', '/system/store/items/{storeItemId}/installations', 'listStoreItemInstallations', 'store.read')]
    public function installations(string $storeItemId, Request $request): JsonResponse
    {
        $item = $this->item($storeItemId);
        $qb = Filters::apply(
            $this->em->createQueryBuilder()->select('x')->from(ExtensionInstallation::class, 'x')->join('x.project', 'p')->where('x.storeItemId = :id')->setParameter('id', $item->getId()),
            $request, ['version' => 'x.version', 'status' => 'x.status'],
        );

        return $this->json(Page::from($request)->query($qb, 'x', ['x.name', 'p.name'], ['installedAt' => 'x.installedAt'], '-installedAt', static fn (ExtensionInstallation $x) => [
            'installationId' => $x->getId(), 'projectId' => $x->projectId(), 'projectName' => $x->getProject()->getName(), 'environmentId' => $x->getEnvironmentId(),
            'version' => $x->getVersion(), 'status' => $x->getStatus(), 'installedAt' => $x->toArray(null, [])['installedAt'],
        ]));
    }

    #[Op('POST', '/system/store/scripts/check', 'checkStoreScripts', 'store.manage')]
    public function check(Request $request): JsonResponse
    {
        $b = Body::from($request);
        $scripts = $this->local->parseContent(Body::of(['scripts' => $b->object('scripts')]))['scripts'];
        $egress = array_map(static fn ($e) => is_string($e) ? $e : throw ProblemException::invalid('egress', 'list of host:port'), $b->optionalList('egress', 0, 100) ?? []);
        $findings = $this->checker->check($scripts, $egress);

        return $this->json(['ok' => !ScriptChecker::hasErrors($findings), 'shellcheck' => false, 'findings' => $findings]);
    }

    /** A local entry; entries of the image catalog cannot be changed (`409 storeitem.not_editable`). */
    private function item(string $id): StoreItem
    {
        if (!str_starts_with($id, 'local.') && Store::find($id) !== null) {
            throw ProblemException::conflict('storeitem.not_editable');
        }

        return $this->local->find($id);
    }

    /** @param list<array<string, mixed>> $findings @return array<string, mixed> */
    private function detail(StoreItem $item, array $findings): array
    {
        $published = $item->getPublishedVersion() === null ? null : $this->local->versionSummary($this->local->version($item, $item->getPublishedVersion()));

        return $this->local->adminView($item, self::OPERATOR) + ['head' => $this->local->versionView($this->local->head($item)), 'published' => $published, 'findings' => $findings];
    }

    private function icon(Body $b): ?string
    {
        $icon = $b->optionalString('icon', 0, 60);

        return $icon === null || $icon === '' ? null : (preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $icon) === 1 ? $icon : throw ProblemException::invalid('icon', 'name of a Lucide icon'));
    }

    private function category(Body $b): ?string
    {
        $category = $b->optionalString('category');

        return $category === null || in_array($category, LocalStore::CATEGORIES, true) ? $category : throw ProblemException::invalid('category', 'one of: '.implode(', ', LocalStore::CATEGORIES));
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, StoreItem $item, array $payload): \App\Entity\Job
    {
        return $this->jobs->enqueue($type, $user, $item->getName(), $payload, null, ['type' => 'storeitem', 'id' => $item->getId()]);
    }
}
