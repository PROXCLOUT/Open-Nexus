<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Backup\RestoreImpact;
use App\Entity\Backup;
use App\Entity\Deployment;
use App\Project\Environments;
use App\Entity\Service;
use App\Entity\User;
use App\Entity\Wire;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Deployments of websites, apps and catalog services; databases have none. */
final class DeploymentController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Access $access, private readonly JobQueue $jobs, private readonly RestoreImpact $impact)
    {
    }

    #[Op('GET', '/services/{serviceId}/deployments', 'listDeployments', 'service.read')]
    public function list(string $serviceId, Request $request): JsonResponse
    {
        $service = $this->deployable($serviceId);
        $qb = $this->em->createQueryBuilder()->select('d')->from(Deployment::class, 'd')->where('d.service = :s')->setParameter('s', $service);
        if (is_string($status = $request->query->get('status'))) {
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }

        return $this->json(Page::from($request)->query($qb, 'd', ['d.ref', 'd.revision'], ['createdAt' => 'd.createdAt', 'status' => 'd.status'], '-createdAt', static fn (Deployment $d) => $d->toArray()));
    }

    #[Op('POST', '/services/{serviceId}/deployments', 'createDeployment', 'service.deploy')]
    public function create(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->deployable($serviceId);
        Environments::assertUsable($service->getEnvironment());
        $body = Body::from($request);
        if (ServiceSpec::isUpload($service)) { // a new version of an uploaded app is an archive that was uploaded before (`createServiceUpload`)
            $id = $body->string('uploadId', 1, 60);
            preg_match(UploadPackages::ID_PATTERN, $id) === 1 || throw ProblemException::invalid('uploadId', 'an id from createServiceUpload');
            $sha = $body->optionalString('sha256', 64, 64);
            $sha === null || preg_match('/^[a-f0-9]{64}$/', $sha) === 1 || throw ProblemException::invalid('sha256', '64 lowercase hex digits');
            $body->has('ref') && throw ProblemException::invalid('ref', 'not allowed for an uploaded app');
            $ref = UploadPackages::ref($id, $sha);
        } else {
            $body->has('uploadId') && throw ProblemException::invalid('uploadId', 'only for an uploaded app');
            $ref = $body->optionalString('ref', 1, 255);
            $ref === null || ServiceSpec::ref($ref) || throw ProblemException::invalid('ref', 'valid branch, tag or commit');
        }
        $this->active($service) && throw ProblemException::conflict('deployment.in_progress');

        $deployment = new Deployment($service, $ref);
        $this->em->persist($deployment);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('service.deploy', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['deploymentId' => $deployment->getId()], $service, ['type' => 'service', 'id' => $service->getId()]));
    }

    #[Op('GET', '/services/{serviceId}/deployments/{deploymentId}', 'getDeployment', 'service.read')]
    public function show(string $serviceId, string $deploymentId): JsonResponse
    {
        return $this->json($this->find($this->deployable($serviceId), $deploymentId)->toArray());
    }

    #[Op('POST', '/services/{serviceId}/rollback', 'rollbackService', 'service.deploy')]
    public function rollback(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->deployable($serviceId);
        $target = $this->find($service, Body::from($request)->string('deploymentId', 1, 26));
        $service->getCurrentDeploymentId() === $target->getId() && throw ProblemException::conflict('deployment.is_current');
        Environments::assertUsable($service->getEnvironment());
        $this->active($service) && throw ProblemException::conflict('deployment.in_progress');
        $later = array_filter(
            $this->em->getRepository(Deployment::class)->findBy(['service' => $service]),
            static fn (Deployment $d) => strcmp($d->getId(), $target->getId()) > 0 && $d->getBackupId() !== null,
        );
        $later === [] && throw ProblemException::conflict('deployment.no_snapshot');
        usort($later, static fn (Deployment $a, Deployment $b) => strcmp($a->getId(), $b->getId()));
        $backup = $this->em->find(Backup::class, (string) $later[0]->getBackupId());
        $impact = $backup === null ? null : $this->impact->of($backup);
        $steps = ['plan.backup_before', ...RestoreImpact::steps($impact), ['plan.rollback_service', ['at' => Wire::iso($target->getCreatedAt()), 'revision' => $target->getRevision() ?? '-']]];
        ($service->getSpec()['exclusiveVolume'] ?? false) === true && $steps[] = 'plan.downtime_announced';

        return $this->planOrJob(
            $request,
            new Plan('service.rollback', $steps, true, $impact),
            fn () => $this->jobs->enqueue('service.rollback', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['deploymentId' => $target->getId()], $service, ['type' => 'service', 'id' => $service->getId()]),
        );
    }

    private function deployable(string $serviceId): Service
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->isDatabase() && throw ProblemException::conflict('service.kind_invalid');

        return $service;
    }

    private function find(Service $service, string $id): Deployment
    {
        $deployment = $this->em->find(Deployment::class, $id);

        return $deployment !== null && $deployment->getService()->getId() === $service->getId() ? $deployment : throw ProblemException::notFound('deployment.not_found');
    }

    private function active(Service $service): bool
    {
        return array_filter($this->em->getRepository(Deployment::class)->findBy(['service' => $service]), static fn (Deployment $d) => $d->isActive()) !== [];
    }
}
