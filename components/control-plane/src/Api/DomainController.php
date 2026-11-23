<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Domain;
use App\Entity\Project;
use App\Entity\Site;
use App\Entity\User;
use App\Dns\DnsTarget;
use App\Job\JobQueue;
use App\Project\HostnamePolicy;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class DomainController extends ApiController
{
    private const HOSTNAME = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/';

    public function __construct(
        private readonly Access $access,
        private readonly JobQueue $jobs,
        private readonly HostnamePolicy $hostnames,
        private readonly EntityManagerInterface $em,
        private readonly DnsTarget $dnsTarget,
    ) {
    }

    #[Route('/projects/{projectId}/domains', methods: 'GET')]
    public function list(string $projectId): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'project.read');

        return $this->json(array_map(fn (Domain $d) => $d->toArray($this->dnsTarget->describe()), $project->getDomains()->toArray()));
    }

    #[Route('/projects/{projectId}/domains', methods: 'POST')]
    public function create(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'domain.manage');
        $body = Body::from($request);
        $hostname = mb_strtolower($body->string('hostname', 1, 253));
        preg_match(self::HOSTNAME, $hostname) || throw ProblemException::invalid('hostname', 'dns name');
        if ($this->hostnames->isReserved($hostname)) {
            throw new ProblemException(422, 'domain.reserved', ['hostname' => $hostname]);
        }

        $site = $this->em->find(Site::class, $body->string('siteId', 1, 26));
        if ($site === null || $site->getProject() !== $project) {
            throw ProblemException::invalid('siteId', 'unknown site');
        }
        if ($this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname])) {
            throw new ProblemException(409, 'domain.exists', ['hostname' => $hostname]);
        }

        $domain = new Domain($project, $site, $hostname);
        $this->em->persist($domain);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) { // lost a race against the check above
            throw new ProblemException(409, 'domain.exists', ['hostname' => $hostname]);
        }
        // No routing yet: `domain.attach` runs once the ownership proof succeeded (DomainVerifier)

        return $this->json($domain->toArray($this->dnsTarget->describe()), 201);
    }

    #[Route('/domains/{domainId}/verify', methods: 'POST')]
    public function verify(string $domainId, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId, 'domain.manage');
        if ($domain->isVerified()) {
            throw new ProblemException(409, 'domain.already_verified', ['hostname' => $domain->getHostname()]);
        }
        if ($domain->getVerificationStatus() === 'failed') {
            $domain->restartVerification();
            $this->em->flush();
        }

        return $this->accepted($this->jobs->enqueue(
            'domain.verify', $domain->getProject(), $user->getEmail(), $domain->getHostname(), ['domainId' => $domain->getId()],
        ));
    }

    #[Route('/domains/{domainId}', methods: 'DELETE')]
    public function delete(string $domainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId, 'domain.manage');
        $plan = new Plan('domain.delete', [['plan.delete_domain', ['hostname' => $domain->getHostname()]]], destructive: true);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue(
            'domain.delete', $domain->getProject(), $user->getEmail(), $domain->getHostname(), ['domainId' => $domain->getId()],
        ));
    }
}
