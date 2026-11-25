<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\User;
use App\Billing\StoreBilling;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Extensions of a project (Stufe 4, only the form): installed with the permissions the person accepted, pinned to the digest of
 * the release, never updated automatically when rights grow, removed in two steps (deactivate with retention, then purge).
 */
final class ExtensionController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly JobQueue $jobs,
        private readonly StoreCatalog $catalog,
        private readonly LocalStore $local,
        private readonly StoreScripts $scripts,
        private readonly StoreEntitlements $entitlements,
        private readonly StoreBilling $billing,
    ) {
    }

    #[Op('GET', '/projects/{projectId}/extensions', 'listProjectExtensions', 'extension.read')]
    public function list(string $projectId, Request $request): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $qb = $this->em->createQueryBuilder()->select('x')->from(ExtensionInstallation::class, 'x')->where('x.project = :p')->setParameter('p', $project);
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('x.status = :status')->setParameter('status', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'x', ['x.name'], ['name' => 'x.name', 'installedAt' => 'x.installedAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/projects/{projectId}/extensions', 'installExtension', 'extension.manage')]
    public function install(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $project->isActive() || throw ProblemException::conflict('project.not_ready');
        $body = Body::from($request);
        $item = $this->catalog->find($body->string('storeItemId', 1, 100));
        ($item['kind'] ?? '') === 'extension' || throw ProblemException::notFound('storeitem.not_found');
        $isLocal = $item['trust'] === 'local';
        $due = null;
        $entity = null;
        if ($isLocal) { // ADR-0018: visible to this person and project, and not disabled
            $entity = $this->local->entity($item['id']);
            $entity !== null && $this->local->installableFor($entity, $project->getSubscription(), $user) || throw ProblemException::notFound('storeitem.not_found');
            $entity->getStatus() === 'published' || throw ProblemException::conflict('storeitem.disabled');
            if (($due = $this->entitlements->due($entity, $project->getSubscription(), $user)) !== null) { // not free for this subscription: it must be collectable
                $this->billing->assertCollectable($due, $project->getSubscription());
            }
        }
        $release = Store::release($item, $body->optionalString('version', 1, 40)) ?? throw ProblemException::invalid('version', 'a released version');
        $class = $item['manifest']['class'];
        if ($class === 'system' || $item['trust'] === 'community' && $class !== 'declarative' && $project->getIsolation()->value === 'standard') {
            throw new ProblemException(422, 'extension.class_not_allowed', ['class' => $class]);
        }
        self::sameSet($this->strings($body, 'acceptPermissions'), $release['permissions']) && self::sameSet($this->strings($body, 'acceptEgress'), $release['egress'])
            || throw new ProblemException(422, 'extension.permissions_mismatch');
        $environmentId = $body->optionalString('environmentId', 1, 26);
        if ($environmentId !== null) {
            $this->em->find(Environment::class, $environmentId)?->projectId() === $project->getId() || throw ProblemException::invalid('environmentId', 'an environment of this project');
        }
        $serviceId = $body->optionalString('serviceId', 1, 26);
        $inputs = null;
        if ($isLocal) {
            $content = $this->local->version($item['id'], $release['version'])->getContent();
            if (array_filter($content['scripts']) !== []) {
                $environmentId !== null || throw new ProblemException(422, 'extension.environment_required');
            }
            if ($serviceId !== null) {
                $service = $this->em->find(Service::class, $serviceId);
                $service !== null && $service->getEnvironment()->getId() === $environmentId || throw ProblemException::invalid('serviceId', 'a service of the environment');
            }
            $inputs = $this->scripts->seal($this->scripts->resolveInputs($content['inputs'], $body->optionalObject('inputs') ?? []));
        }
        $this->em->getRepository(ExtensionInstallation::class)->findOneBy(['project' => $project, 'storeItemId' => $item['id'], 'environmentId' => $environmentId, 'status' => ['installing', 'active', 'disabled']]) !== null
            && throw ProblemException::conflict('extension.exists');

        return $this->planOrJob(
            $request,
            new Plan('extension.install', [['plan.install_extension', ['name' => $item['name'], 'version' => $release['version']]], ['plan.extension_permissions', ['count' => count($release['permissions'])]], ['plan.extension_egress', ['count' => count($release['egress'])]], ...($due === null ? [] : [StoreEntitlements::chargeStep($item['name'], $due)])]),
            function () use ($project, $item, $release, $environmentId, $user, $inputs, $serviceId, $due, $entity) {
                $charge = $due === null ? null : $this->billing->charge($entity, $project->getSubscription(), $due, 'extension', $user->getEmail());
                $installation = new ExtensionInstallation($project, $environmentId, $item['id'], $item['name'], $release['version'], $release['digest'], $item['manifest']['class'], $item['trust'], $release['permissions'], $release['egress'], $user->getEmail());
                $inputs === null || $installation->setInputs($inputs, $serviceId);
                $this->em->persist($installation);
                $this->em->flush();
                $charge === null || $this->billing->attach($charge, $installation->getId());

                return $this->job('extension.install', $user, $installation);
            },
        );
    }

    #[Op('GET', '/projects/{projectId}/extensions/{installationId}', 'getExtensionInstallation', 'extension.read')]
    public function show(string $projectId, string $installationId): JsonResponse
    {
        return $this->json($this->view($this->installation($projectId, $installationId)));
    }

    #[Op('PATCH', '/projects/{projectId}/extensions/{installationId}', 'setExtensionEnabled', 'extension.manage')]
    public function setEnabled(string $projectId, string $installationId, Request $request): JsonResponse
    {
        $installation = $this->installation($projectId, $installationId);
        $enabled = Body::from($request)->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'required');
        $status = $installation->getStatus();
        $status === 'revoked' && throw ProblemException::conflict('extension.revoked');
        if ($status === 'removed') { // the way back during the retention time (N1)
            if (!$enabled || ($installation->getDataRetainedUntil() ?? new \DateTimeImmutable('-1 second')) <= new \DateTimeImmutable()) {
                throw ProblemException::conflict('extension.not_removed');
            }
            $installation->restore();
        } elseif (in_array($status, ['active', 'disabled'], true)) {
            $installation->setStatus($enabled ? 'active' : 'disabled');
        } else {
            throw ProblemException::conflict('extension.not_removed');
        }
        $this->em->flush();

        return $this->json($this->view($installation));
    }

    #[Op('DELETE', '/projects/{projectId}/extensions/{installationId}', 'removeExtension', 'extension.manage')]
    public function remove(string $projectId, string $installationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $installation = $this->installation($projectId, $installationId);
        in_array($installation->getStatus(), ['active', 'disabled', 'failed', 'revoked'], true) || throw ProblemException::conflict('extension.not_removed');
        $until = (new \DateTimeImmutable('+'.ExtensionInstallation::RETENTION_DAYS.' days'))->format('Y-m-d\TH:i:s\Z');

        return $this->planOrJob(
            $request,
            new Plan('extension.remove', [['plan.remove_extension', ['name' => $installation->getName()]], ['plan.extension_data_retained', ['until' => $until]]]),
            fn () => $this->job('extension.remove', $user, $installation),
        );
    }

    #[Op('POST', '/projects/{projectId}/extensions/{installationId}/update', 'updateExtension', 'extension.manage')]
    public function update(string $projectId, string $installationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $installation = $this->installation($projectId, $installationId);
        $installation->getStatus() === 'revoked' && throw ProblemException::conflict('extension.revoked');
        in_array($installation->getStatus(), ['active', 'disabled'], true) || throw ProblemException::conflict('extension.not_removed');
        $body = Body::from($request);
        $item = $this->catalog->find($installation->getStoreItemId()) ?? throw ProblemException::notFound('storeitem.not_found');
        $release = Store::release($item, $body->optionalString('toVersion', 1, 40)) ?? throw ProblemException::invalid('toVersion', 'a released version');
        $release['digest'] === $installation->getDigest() && throw ProblemException::conflict('extension.up_to_date');

        $added = array_values(array_diff($release['permissions'], $installation->getGrantedPermissions()));
        $addedEgress = array_values(array_diff($release['egress'], $installation->getEgress()));
        if ($added !== [] || $addedEgress !== []) { // more rights are never granted silently (N1)
            self::sameSet($this->strings($body, 'acceptPermissions'), $release['permissions']) && self::sameSet($this->strings($body, 'acceptEgress'), $release['egress'])
                || throw ProblemException::conflict('extension.permission_change_requires_consent', ['addedPermissions' => implode(',', $added), 'addedEgress' => implode(',', $addedEgress)]);
        }

        if ($item['trust'] === 'local') { // inputs the new version adds; the stored ones stay (validated in the plan, stored on confirm)
            $content = $this->local->version($item['id'], $release['version'])->getContent();
            $resolved = $this->scripts->resolveInputs($content['inputs'], $body->optionalObject('inputs') ?? [], $installation->getInputs());
            if ($body->confirmed()) {
                $installation->setInputs($this->scripts->seal($resolved), $installation->getServiceId());
                $this->em->flush();
            }
        }

        return $this->planOrJob(
            $request,
            new Plan('extension.update', [['plan.update_extension', ['name' => $installation->getName(), 'from' => $installation->getVersion(), 'to' => $release['version']]], ['plan.extension_permissions_added', ['count' => count($added) + count($addedEgress)]]]),
            fn () => $this->job('extension.update', $user, $installation, ['toVersion' => $release['version']]),
        );
    }

    #[Op('POST', '/projects/{projectId}/extensions/{installationId}/purge', 'purgeExtension', 'extension.manage')]
    public function purge(string $projectId, string $installationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $installation = $this->installation($projectId, $installationId);
        $installation->getStatus() === 'removed' || throw ProblemException::conflict('extension.not_removed');

        return $this->planOrJob(
            $request,
            new Plan('extension.purge', [['plan.purge_extension', ['name' => $installation->getName()]]], true),
            fn () => $this->job('extension.purge', $user, $installation),
        );
    }

    /** @return list<string> */
    private function strings(Body $body, string $key): array
    {
        return array_map(static fn ($v) => is_string($v) ? $v : throw ProblemException::invalid($key, 'list of strings'), $body->optionalList($key, 0, 100) ?? []);
    }

    /** @param list<string> $a @param list<string> $b */
    private static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return array_values(array_unique($a)) === array_values(array_unique($b));
    }

    private function installation(string $projectId, string $installationId): ExtensionInstallation
    {
        $project = $this->access->load(Project::class, $projectId);
        $installation = $this->em->find(ExtensionInstallation::class, $installationId);

        return $installation !== null && $installation->projectId() === $project->getId() ? $installation : throw ProblemException::notFound('extension.not_found');
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, ExtensionInstallation $installation, array $payload = []): Job
    {
        return $this->jobs->enqueue($type, $user, $installation->getName(), ['installationId' => $installation->getId()] + $payload, $installation, ['type' => 'extension', 'id' => $installation->getId()]);
    }

    /** @return array<string, mixed> */
    private function view(ExtensionInstallation $installation): array
    {
        $item = $this->catalog->find($installation->getStoreItemId());
        $latest = $item === null ? null : Store::release($item);
        $update = null;
        if ($latest !== null && $latest['digest'] !== $installation->getDigest() && in_array($installation->getStatus(), ['active', 'disabled'], true)) {
            $added = array_values(array_diff($latest['permissions'], $installation->getGrantedPermissions()));
            $addedEgress = array_values(array_diff($latest['egress'], $installation->getEgress()));
            $update = ['version' => $latest['version'], 'digest' => $latest['digest'], 'permissionsChanged' => $added !== [] || $addedEgress !== [], 'addedPermissions' => $added, 'addedEgress' => $addedEgress, 'security' => false];
        }

        return $installation->toArray($update, $this->access->permissions($installation, ['extension.']));
    }
}
