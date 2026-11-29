<?php

declare(strict_types=1);

namespace App\Project;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Auth\Approvals;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\User;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Plan\Limits;
use App\Security\Access;
use App\Security\PurgeNow;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Environments: staging (clone of production), preview (per branch), promote, deletion with grace period, egress, compose check. */
final class EnvironmentController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Usage $usage,
        private readonly JobQueue $jobs,
        private readonly CellLifecycle $lifecycle,
        private readonly Cells $cells,
        private readonly Audit $audit,
        private readonly Approvals $approvals,
        private readonly EnvironmentReset $reset,
    ) {
    }

    #[Op('GET', '/projects/{projectId}/environments', 'listEnvironments', 'project.read')]
    public function list(string $projectId, Request $request): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $qb = $this->em->createQueryBuilder()->select('e')->from(Environment::class, 'e')->where('e.project = :p')->setParameter('p', $project);
        if (is_string($kind = $request->query->get('kind'))) {
            $qb->andWhere('e.kind = :kind')->setParameter('kind', $kind);
        }

        return $this->json(Page::from($request)->query($qb, 'e', ['e.name'], ['kind' => 'e.kind', 'name' => 'e.name', 'createdAt' => 'e.createdAt'], 'createdAt', $this->view(...)));
    }

    #[Op('POST', '/projects/{projectId}/environments', 'createEnvironment', 'project.manage')]
    public function create(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $body = Body::from($request);
        $kind = $body->string('kind');
        in_array($kind, ['staging', 'preview'], true) || throw ProblemException::invalid('kind', 'staging or preview');
        $name = $body->string('name', 2, 60);
        $project->isActive() || throw ProblemException::conflict($project->isSuspended() ? 'subscription.suspended' : 'project.not_ready');

        $max = $project->effectiveLimits()['maxEnvironmentsPerProject'];
        $others = $this->em->createQuery('SELECT COUNT(e.id) FROM '.Environment::class." e WHERE e.project = :p AND e.kind <> 'production' AND e.status NOT IN ('pending_deletion', 'deleting')")->setParameter('p', $project)->getSingleScalarResult();
        $others >= $max && throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxEnvironmentsPerProject', 'max' => $max]);

        $source = $this->source($project, $body->optionalString('cloneFromId', 1, 26));
        $source->isActive() || throw ProblemException::conflict('environment.not_ready');
        $copyData = $body->optionalBool('copyData') ?? $kind === 'staging';
        $expires = $this->time($body->optionalString('expiresAt'), $kind);
        $limits = $body->has('limits') ? $this->cellLimits($project, $body->object('limits')) : null;
        $limitsText = $limits ?? (new Environment($project, $kind, $name))->cellLimits();

        $plan = new Plan('environment.create', [
            ['plan.clone_environment', ['from' => $source->getName(), 'kind' => $kind]],
            'plan.secrets_not_copied',
            ['plan.cell_create', ['limits' => sprintf('%s vCPU, %d MB, %d GB', $limitsText['cpu'], $limitsText['memoryMB'], $limitsText['diskGB'])]],
        ]);

        return $this->planOrJob($request, $plan, function () use ($project, $kind, $name, $body, $source, $copyData, $expires, $limits, $user) {
            $environment = new Environment($project, $kind, $name, $body->optionalString('branch', 1, 255), $source->getId(), $limits, $expires);
            $this->em->persist($environment);
            $this->em->flush();

            return $this->jobs->enqueue('environment.create', $user, $environment->cellId(), ['environmentId' => $environment->getId(), 'copyData' => $copyData], $environment, ['type' => 'environment', 'id' => $environment->getId()]);
        });
    }

    #[Op('GET', '/environments/{environmentId}', 'getEnvironment', 'project.read')]
    public function show(string $environmentId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Environment::class, $environmentId)));
    }

    #[Op('PATCH', '/environments/{environmentId}', 'updateEnvironment', 'project.manage')]
    public function update(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $environment->isPendingDeletion() && throw Environments::notReady($environment);
        $body = Body::from($request);
        $limits = $body->has('limits') ? $this->cellLimits($environment->getProject(), $body->object('limits')) : $environment->getLimits();
        $expires = $body->has('expiresAt') ? $this->time($body->optionalString('expiresAt'), $environment->getKind()) : $environment->getExpiresAt();

        $changed = $limits != $environment->getLimits();
        $environment->update($body->optionalString('name', 2, 60) ?? $environment->getName(), $expires, $limits);
        $this->audit->record($user->getEmail(), 'environment.update', $environment->cellId(), ['environmentId' => $environment->getId()], $environment->getSubscription());
        $this->em->flush();
        $changed && $this->jobs->enqueue('project.apply_limits', $user, $environment->cellId(), ['projectId' => $environment->projectId()], $environment->getProject(), ['type' => 'environment', 'id' => $environment->getId()]);

        return $this->json($this->view($environment));
    }

    #[Op('DELETE', '/environments/{environmentId}', 'deleteEnvironment', 'project.manage')]
    public function delete(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        in_array($environment->getStatus(), ['provisioning', 'pending_deletion', 'deleting'], true) && throw Environments::notReady($environment);
        $purgeAfter = (new \DateTimeImmutable('+'.Project::GRACE_DAYS.' days'))->format('Y-m-d\TH:i:s\Z');
        if ($environment->isProduction()) {
            return $this->deleteProduction($environment, $request, $user, $purgeAfter);
        }

        return $this->planOrJob(
            $request,
            new Plan('environment.delete', [['plan.delete_environment', ['name' => $environment->getName()]], ['plan.mark_deleted', ['purgeAfter' => $purgeAfter]]], true),
            fn () => $this->job('environment.delete', $user, $environment),
        );
    }

    /**
     * Production alone: only with a successor (an active staging or preview of the project, `successorId`) that takes over the role first;
     * with no other environment `409 environment.production_only` (delete the project or reset the environment instead). Owner and administrators
     * of the project (`project.delete`), like deleting the project.
     */
    private function deleteProduction(Environment $production, Request $request, User $user, string $purgeAfter): JsonResponse
    {
        $this->access->require($production, 'project.delete');
        $candidates = $this->successors($production);
        $candidates === [] && throw ProblemException::conflict('environment.production_only');
        $id = Body::from($request)->string('successorId', 1, 26);
        $successor = array_values(array_filter($candidates, static fn (Environment $e) => $e->getId() === $id))[0] ?? throw ProblemException::invalid('successorId', 'an active staging or preview environment of this project');

        return $this->planOrJob(
            $request,
            new Plan('environment.delete_production', [
                ['plan.promote_successor', ['successor' => $successor->getName(), 'name' => $production->getName()]],
                'plan.production_domains_not_moved',
                ['plan.delete_environment', ['name' => $production->getName()]],
                ['plan.mark_deleted', ['purgeAfter' => $purgeAfter]],
            ], true),
            fn () => $this->job('environment.delete_production', $user, $production, ['successorId' => $successor->getId()]),
        );
    }

    /** @return list<Environment> environments that can take over the production role */
    private function successors(Environment $production): array
    {
        return array_values($this->em->getRepository(Environment::class)->findBy(['project' => $production->getProject(), 'kind' => ['staging', 'preview'], 'status' => 'active'], ['createdAt' => 'ASC', 'id' => 'ASC']));
    }

    /**
     * "Umgebung zurücksetzen": every service and what hangs on them goes, the environment, its cell, temporary address, domains and backups stay;
     * one snapshot first, so it can be undone for the retention period. Also for the production environment. Owner and administrators of the project.
     */
    #[Op('POST', '/environments/{environmentId}/reset', 'resetEnvironment', 'project.delete')]
    public function reset(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $body = Body::from($request);
        $deleteVariables = $body->optionalBool('deleteVariables') ?? false;
        $wipeFiles = $body->optionalBool('wipeFiles') ?? false;
        $count = $this->reset->counts($environment);
        $label = $environment->getName();

        return $this->planOrJob(
            $request,
            new Plan('environment.reset', [
                ['plan.reset_services', ['name' => $label, 'services' => $count['services'], 'databases' => $count['databases'], 'cron' => $count['cron'], 'sshUsers' => $count['sshUsers']]],
                ['plan.reset_snapshot_first', ['name' => $label]],
                $deleteVariables ? ['plan.reset_variables_deleted', ['count' => $count['variables']]] : 'plan.reset_variables_kept',
                $wipeFiles ? 'plan.reset_files_wiped' : 'plan.reset_files_kept',
                'plan.reset_domains_detached',
                'plan.reset_charges_released',
                'plan.reset_keeps',
                'plan.reset_restore_how',
            ], true),
            fn () => $this->job('environment.reset', $user, $environment, ['deleteVariables' => $deleteVariables, 'wipeFiles' => $wipeFiles]),
        );
    }

    #[Op('POST', '/environments/{environmentId}/undelete', 'undeleteEnvironment', 'project.manage')]
    public function undelete(string $environmentId, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $environment->isPendingDeletion() || throw ProblemException::conflict('environment.not_ready');
        $environment->getProject()->isPendingDeletion() && throw ProblemException::conflict('project.not_ready');
        $this->lifecycle->undelete($environment);
        $this->audit->record($user->getEmail(), 'environment.undelete', $environment->cellId(), ['environmentId' => $environment->getId()], $environment->getSubscription());
        $this->em->flush();

        return $this->json($this->view($environment));
    }

    #[Op('POST', '/environments/{environmentId}/purge', 'purgeEnvironment', 'project.delete')]
    public function purge(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $environment->isPendingDeletion() || throw ProblemException::conflict('environment.not_ready');
        ($environment->getPurgeAfter() ?? new \DateTimeImmutable()) > new \DateTimeImmutable() && throw ProblemException::conflict('environment.grace_period_active');

        return $this->planOrJob(
            $request,
            new Plan('environment.purge', [['plan.purge_environment', ['name' => $environment->getName()]], 'plan.second_signature'], true),
            fn () => $this->job('environment.purge', $user, $environment, ['approval' => $this->approvals->envelope(Body::from($request), $user, 'cell.purge', $environment->cellId())]),
        );
    }

    /**
     * "Endgültig löschen" (operator, `system.purge`): the environment is deleted for good at once, without the retention period, whether it is
     * active or already pending deletion. nexusd still wants the second signature, over `cell.purge_now`.
     */
    #[Op('POST', '/environments/{environmentId}/purge-now', 'purgeEnvironmentNow', PurgeNow::CAPABILITY)]
    public function purgeNow(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $environment->isProduction() && throw ProblemException::conflict('environment.production_protected');
        in_array($environment->getStatus(), ['provisioning', 'deleting'], true) && throw Environments::notReady($environment);
        $body = Body::from($request);
        $reason = PurgeNow::reason($body);
        PurgeNow::assertName($body, $environment->getName());

        return $this->planOrJob(
            $request,
            new Plan('environment.purge_now', [
                ['plan.purge_now_environment', ['name' => $environment->getName(), 'services' => $this->count(Service::class, 'x.environment', $environment), 'domains' => $this->count(\App\Entity\Domain::class, 'x.environment', $environment), 'backups' => $this->count(\App\Entity\Backup::class, 'x.environment', $environment)]],
                ['plan.purge_now_reason', ['reason' => $reason]],
                'plan.purge_now_irreversible',
                'plan.purge_now_second_signature',
            ], true),
            fn () => $this->job('environment.purge_now', $user, $environment, ['reason' => $reason, 'name' => $environment->getName(), 'approval' => $this->approvals->forCells($body, $user, [$environment->cellId()], 'cell.purge_now')[$environment->cellId()]]), // a signature for this cell alone or one batch signature that covers it (bulk deletion)
        );
    }

    private function count(string $class, string $field, object $subject): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(x.id) FROM '.$class.' x WHERE '.$field.' = :s')->setParameter('s', $subject)->getSingleScalarResult();
    }

    #[Op('POST', '/environments/{environmentId}/promote', 'promoteEnvironment', 'project.manage')]
    public function promote(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $environment->isProduction() && throw ProblemException::conflict('environment.not_promotable');
        $environment->isActive() || throw ProblemException::conflict('environment.not_ready');
        $production = $this->em->getRepository(Environment::class)->findOneBy(['project' => $environment->getProject(), 'kind' => 'production']) ?? throw ProblemException::conflict('environment.not_ready');
        $production->isActive() || throw ProblemException::conflict('environment.not_ready');

        $only = Body::from($request)->optionalList('serviceIds');
        $pairs = Promotion::pairs($this->em, $environment, $production, $only === null ? null : array_map(static fn ($id) => is_string($id) ? $id : throw ProblemException::invalid('serviceIds', 'list of ids'), $only));
        $pairs === [] && throw ProblemException::invalid('serviceIds', 'no service with a deployment to promote');
        $steps = ['plan.backup_before', ['plan.promote_environment', ['from' => $environment->getName(), 'to' => $production->getName(), 'count' => count($pairs)]], 'plan.deploy_with_health_check'];
        array_filter($pairs, static fn (array $p) => ($p['target']->getSpec()['exclusiveVolume'] ?? false) === true) === [] || $steps[] = 'plan.downtime_announced';

        return $this->planOrJob(
            $request,
            new Plan('environment.promote', $steps),
            fn () => $this->job('environment.promote', $user, $environment, ['serviceIds' => array_map(static fn (array $p) => $p['source']->getId(), $pairs)]),
        );
    }

    #[Op('GET', '/environments/{environmentId}/egress', 'getEnvironmentEgress', 'project.read')]
    public function egress(string $environmentId): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);

        return $this->json(Egress::view($environment->getProject(), $environment));
    }

    #[Op('PUT', '/environments/{environmentId}/egress', 'setEnvironmentEgress', 'project.manage')]
    public function setEgress(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $rule = Egress::parse(Body::from($request), true);
        if ($rule['inherit']) {
            $environment->setEgress(null, [], $user->getEmail());
        } else {
            Egress::assertNarrower($rule['mode'], $rule['allow'], Egress::ofProject($environment->getProject()));
            $environment->setEgress($rule['mode'], $rule['allow'], $user->getEmail());
        }
        if ($environment->getStatus() === 'active') {
            try {
                $this->lifecycle->applyEgress($environment);
            } catch (NexusdException $e) {
                throw new ProblemException($e->httpStatus === 400 ? 422 : 503, $e->httpStatus === 400 ? $e->errorCode : 'nexusd.unavailable');
            }
        }
        $this->audit->record($user->getEmail(), 'environment.egress', $environment->cellId(), ['environmentId' => $environment->getId(), 'inherit' => $rule['inherit']], $environment->getSubscription());
        $this->em->flush();

        return $this->json(Egress::view($environment->getProject(), $environment));
    }

    /** Dry run of the compose rules: nexusd checks (`compose.check`), and does so again at deployment. */
    #[Op('POST', '/environments/{environmentId}/compose-check', 'checkCompose', 'service.manage')]
    public function checkCompose(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $spec = Body::from($request)->string('compose', 1, 262144);
        $environment->isActive() || throw ProblemException::conflict('environment.not_ready');
        try {
            $result = $this->cells->client($environment)->call('compose.check', ['spec' => $spec, 'exceptions' => []]);
        } catch (NexusdException $e) {
            throw new ProblemException(503, 'nexusd.unavailable');
        }

        return $this->json([
            'ok' => (bool) ($result['ok'] ?? false),
            'violations' => array_map(static fn (array $v) => ['ruleId' => $v['rule'], 'titleKey' => 'security.rule.'.$v['rule'].'.title', 'service' => $v['service'] ?? null, 'path' => $v['path'] ?? null], $result['violations'] ?? []),
        ]);
    }

    private function source(Project $project, ?string $id): Environment
    {
        $source = $id === null
            ? $this->em->getRepository(Environment::class)->findOneBy(['project' => $project, 'kind' => 'production'])
            : $this->em->find(Environment::class, $id);

        return $source !== null && $source->getProject()->getId() === $project->getId() ? $source : throw ProblemException::invalid('cloneFromId', 'an environment of this project');
    }

    private function time(?string $value, string $kind): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $kind === 'preview' || throw ProblemException::invalid('expiresAt', 'only for preview environments');
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            throw ProblemException::invalid('expiresAt', 'RFC 3339 time');
        }
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{cpu: float, memoryMB: int, diskGB: int}
     */
    private function cellLimits(Project $project, array $raw): array
    {
        $parsed = Limits::parseOverrides(array_intersect_key($raw, ['cpu' => 1, 'memoryMB' => 1, 'diskGB' => 1]));
        array_keys($parsed) === ['cpu', 'memoryMB', 'diskGB'] || count($parsed) === 3 || throw ProblemException::invalid('limits', 'cpu, memoryMB and diskGB');
        $effective = Limits::narrow($project->effectiveLimits(), $parsed);

        return Limits::cell($effective);
    }

    /** @param array<string, mixed> $payload */
    private function job(string $type, User $user, Environment $environment, array $payload = []): Job
    {
        return $this->jobs->enqueue($type, $user, $environment->cellId(), ['environmentId' => $environment->getId()] + $payload, $environment, ['type' => 'environment', 'id' => $environment->getId()]);
    }

    /** @return array<string, mixed> */
    private function view(Environment $environment): array
    {
        return $environment->toArray($this->usage->forApi($environment), $this->access->permissions($environment, ProjectController::PERMISSION_PREFIXES));
    }
}
