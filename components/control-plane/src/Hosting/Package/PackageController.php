<?php

declare(strict_types=1);

namespace App\Hosting\Package;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\ProjectPackage;
use App\Entity\Service;
use App\Entity\User;
use App\Job\JobQueue;
use App\Project\Environments;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** npm and apt packages in the cell of an environment (never on the host, ADR-0015): lookup, plan with scan, install, disable, remove. */
final class PackageController extends ApiController
{
    private const NPM_NAME = '#^(@[a-z0-9~-][a-z0-9._~-]*/)?[a-z0-9~-][a-z0-9._~-]*$#';
    private const APT_NAME = '/^[a-z0-9][a-z0-9+.-]+$/';
    private const SNAPSHOT = '/^[0-9]{8}T[0-9]{6}Z$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly PackageResolver $resolver,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/store/packages/lookup', 'lookupPackage', 'package.read')]
    public function lookup(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $source = $this->source((string) $request->query->get('source', ''));
        $name = $this->name($source, (string) $request->query->get('name', ''));
        $version = is_string($v = $request->query->get('version')) && $v !== '' ? mb_substr($v, 0, 100) : null;
        $snapshot = $this->snapshot($source, $request->query->get('snapshot'));
        $service = $this->anyService($user);
        $r = $this->resolver->resolve($service, $source, $name, $version, $snapshot);
        $resolved = $r['resolved'];

        return $this->json([
            'source' => $source, 'name' => (string) ($resolved['name'] ?? $name), 'version' => (string) ($resolved['version'] ?? ''), 'integrity' => $resolved['integrity'] ?? null, 'sha256' => $resolved['sha256'] ?? null,
            'snapshot' => $snapshot, 'license' => $resolved['license'] ?? null, 'availableVersions' => [], 'trust' => $r['trust'], 'sourceId' => $r['sourceId'], 'scan' => $r['scan'],
        ]);
    }

    #[Op('GET', '/projects/{projectId}/packages', 'listProjectPackages', 'package.read')]
    public function list(string $projectId, Request $request): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $qb = $this->em->createQueryBuilder()->select('p')->from(ProjectPackage::class, 'p')->where('p.project = :project')->setParameter('project', $project);
        Filters::apply($qb, $request, ['source' => 'p.source', 'environmentId' => 'IDENTITY(p.environment)', 'serviceId' => 'IDENTITY(p.service)', 'status' => 'p.status']);

        return $this->json(Page::from($request)->query($qb, 'p', ['p.name'], ['name' => 'p.name', 'installedAt' => 'p.installedAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/projects/{projectId}/packages', 'installProjectPackage', 'package.manage')]
    public function install(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId);
        $b = Body::from($request);
        $source = $this->source($b->string('source'));
        $name = $this->name($source, $b->string('name', 1, 214));
        $snapshot = $this->snapshot($source, $b->optionalString('snapshot'));
        $source === 'apt' && $snapshot === null && throw ProblemException::invalid('snapshot', 'required for apt');
        $environment = $this->environment($project, $b->string('environmentId', 1, 26));
        Environments::assertUsable($environment);
        $service = $this->service($environment, $b->string('serviceId', 1, 26));
        $allowScripts = $b->optionalBool('allowScripts') ?? false;
        $reason = $b->optionalString('allowScriptsReason', 0, 300);
        $allowScripts && ($source !== 'npm' || $reason === null) && throw ProblemException::invalid('allowScriptsReason', 'required with allowScripts (npm only)');
        $this->em->getRepository(ProjectPackage::class)->findOneBy(['service' => $service, 'source' => $source, 'name' => $name]) === null || throw ProblemException::conflict('package.exists');

        $r = $this->resolver->resolve($service, $source, $name, $b->optionalString('version', 1, 100), $snapshot);
        $resolved = $r['resolved'];
        $version = (string) ($resolved['version'] ?? '');
        $checksum = $source === 'npm' ? ($resolved['integrity'] ?? null) : ($resolved['sha256'] ?? null);
        $reasons = $r['blockReasons'];

        if (!$b->confirmed()) {
            $steps = [['plan.package_install', ['name' => $name, 'version' => $version, 'count' => count($r['tree'])]]];
            $source === 'npm' && $steps[] = $allowScripts ? ['plan.package_scripts_allowed', ['name' => $name]] : 'plan.package_scripts_blocked';
            $r['scan']['scripts'] === [] || $steps[] = ['plan.package_scripts_found', ['count' => count($r['scan']['scripts'])]];

            return $this->json((new Plan('package.install', $steps))->toArray() + [
                'scan' => $r['scan'],
                'resolved' => ['name' => (string) ($resolved['name'] ?? $name), 'version' => $version, 'integrity' => $resolved['integrity'] ?? null, 'sha256' => $resolved['sha256'] ?? null, 'snapshot' => $snapshot],
                'blocked' => $reasons !== [], 'blockReasons' => $reasons,
            ]);
        }
        $given = $b->optionalString('version');
        $integrity = $b->optionalString('integrity');
        ($given === null || $integrity === null) && throw ProblemException::invalid($given === null ? 'version' : 'integrity', 'required with confirm');
        ($given !== $version || $integrity !== $checksum) && throw ProblemException::conflict('package.plan_changed');
        in_array('license_forbidden', $reasons, true) && throw new ProblemException(422, 'package.license_forbidden');
        in_array('integrity_mismatch', $reasons, true) && throw ProblemException::conflict('package.integrity_mismatch');

        $package = new ProjectPackage($project, $environment, $service, $source, $name, $version, $source === 'npm' ? $checksum : null, $source === 'apt' ? $checksum : null, $snapshot, $allowScripts, $reason, $r['trust'], $r['sourceId'], $r['scan']['osv']['findings'], $b->optionalBool('dev') ?? false);
        $this->em->persist($package);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('package.install', $user, $name, ['packageId' => $package->getId()], $package, ['type' => 'package', 'id' => $package->getId()]));
    }

    #[Op('GET', '/projects/{projectId}/packages/{packageId}', 'getProjectPackage', 'package.read')]
    public function show(string $projectId, string $packageId): JsonResponse
    {
        return $this->json($this->view($this->find($projectId, $packageId)));
    }

    #[Op('PATCH', '/projects/{projectId}/packages/{packageId}', 'updateProjectPackage', 'package.manage')]
    public function update(string $projectId, string $packageId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $package = $this->find($projectId, $packageId);
        $b = Body::from($request);
        $enabled = $b->optionalBool('enabled');
        $allow = $b->optionalBool('allowScripts');
        $reason = $b->optionalString('allowScriptsReason', 0, 300);
        $allow === true && ($package->getSource() !== 'npm' || $reason === null) && throw ProblemException::invalid('allowScriptsReason', 'required with allowScripts (npm only)');
        in_array($package->getStatus(), ['installing', 'removing'], true) && throw ProblemException::conflict('package.busy');
        $enabled === null && $allow === null && throw ProblemException::invalid('enabled', 'enabled or allowScripts');

        return $this->accepted($this->jobs->enqueue('package.update', $user, $package->getName(), ['packageId' => $package->getId(), 'enabled' => $enabled, 'allowScripts' => $allow, 'reason' => $reason], $package, ['type' => 'package', 'id' => $package->getId()]));
    }

    #[Op('DELETE', '/projects/{projectId}/packages/{packageId}', 'deleteProjectPackage', 'package.manage')]
    public function delete(string $projectId, string $packageId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $package = $this->find($projectId, $packageId);
        $package->getStatus() === 'disabled' || throw ProblemException::conflict('package.not_deactivated');

        return $this->planOrJob(
            $request,
            new Plan('package.remove', [['plan.package_remove', ['name' => $package->getName(), 'service' => $package->getService()->getName()]]], true),
            fn () => $this->jobs->enqueue('package.remove', $user, $package->getName(), ['packageId' => $package->getId()], $package, ['type' => 'package', 'id' => $package->getId()]),
        );
    }

    private function source(string $source): string
    {
        return in_array($source, ['npm', 'apt'], true) ? $source : throw ProblemException::invalid('source', 'npm or apt');
    }

    private function name(string $source, string $name): string
    {
        $ok = $source === 'npm' ? preg_match(self::NPM_NAME, $name) === 1 : preg_match(self::APT_NAME, $name) === 1;

        return $ok && strlen($name) <= 214 ? $name : throw ProblemException::invalid('name', 'package name');
    }

    private function snapshot(string $source, mixed $snapshot): ?string
    {
        if (!is_string($snapshot) || $snapshot === '') {
            return null;
        }
        $source === 'apt' && preg_match(self::SNAPSHOT, $snapshot) === 1 || throw ProblemException::invalid('snapshot', 'YYYYMMDDTHHMMSSZ, apt only');

        return $snapshot;
    }

    private function environment(Project $project, string $id): Environment
    {
        $environment = $this->em->find(Environment::class, $id);

        return $environment !== null && $environment->getProject()->getId() === $project->getId() ? $environment : throw ProblemException::notFound('environment.not_found');
    }

    private function service(Environment $environment, string $id): Service
    {
        $service = $this->em->find(Service::class, $id);

        return $service !== null && $service->getEnvironment()->getId() === $environment->getId() && !$service->isDatabase() ? $service : throw ProblemException::notFound('service.not_found');
    }

    /** `package.resolve` needs a cell and a service: the lookup uses one the user may see */
    private function anyService(User $user): Service
    {
        $qb = Visibility::environments($this->em->createQueryBuilder()->select('s')->from(Service::class, 's')->join('s.environment', 'e'), 'e', $user)
            ->andWhere("e.status = 'active' AND s.kind <> 'database'")->orderBy('s.id')->setMaxResults(1);

        return $qb->getQuery()->getOneOrNullResult() ?? throw new ProblemException(422, 'package.no_cell');
    }

    private function find(string $projectId, string $id): ProjectPackage
    {
        $project = $this->access->load(Project::class, $projectId);
        $package = $this->em->find(ProjectPackage::class, $id);

        return $package !== null && $package->getProject()->getId() === $project->getId() ? $package : throw ProblemException::notFound('package.not_found');
    }

    /** @return array<string, mixed> */
    private function view(ProjectPackage $package): array
    {
        return $package->toArray($this->access->permissions($package, ['package.']));
    }
}
