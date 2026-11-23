<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\Environment;
use App\Api\Filters;
use App\Project\Environments;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use App\Security\Visibility;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class DomainController extends ApiController
{
    private const SORTABLE = ['hostname' => 'd.hostname', 'createdAt' => 'd.createdAt', 'certificate' => 'd.certificate'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Hostnames $hostnames,
        private readonly DnsTarget $dnsTarget,
        private readonly Usage $usage,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/domains', 'listDomains', 'domain.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::environments($this->query()->join('d.environment', 'e'), 'e', $user);
        Filters::apply($qb, $request, Filters::scope('e') + ['verification' => 'd.verificationStatus', 'serviceId' => 'IDENTITY(d.service)']);

        return $this->json($this->page($request, $qb));
    }

    #[Op('POST', '/environments/{environmentId}/domains', 'createDomain', 'domain.manage')]
    public function create(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        Environments::assertUsable($environment);
        $body = Body::from($request);
        $hostname = $this->hostnames->normalizeForUser($body->string('hostname', 1, 253));
        $service = $body->optionalString('serviceId', 1, 26) === null ? null : $this->service($environment, $body->string('serviceId', 1, 26));
        $this->usage->assertRoom($environment, 'maxDomains');

        $domain = new Domain($environment, $hostname, $service);
        $this->em->persist($domain);
        $this->em->flush();

        return $this->json($this->view($domain), 201);
    }

    #[Op('GET', '/domains/{domainId}', 'getDomain', 'domain.read')]
    public function show(string $domainId): JsonResponse
    {
        return $this->json($this->view($this->access->load(Domain::class, $domainId)));
    }

    #[Op('PATCH', '/domains/{domainId}', 'updateDomain', 'domain.manage')]
    public function update(string $domainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId);
        $body = Body::from($request);
        $body->has('serviceId') || throw ProblemException::invalid('serviceId', 'required');
        $domain->routeTo($body->optionalString('serviceId', 1, 26) === null ? null : $this->service($domain->getEnvironment(), $body->string('serviceId', 1, 26)));
        $this->em->flush();
        $domain->isVerified() && $this->jobs->enqueue('domain.route', $user, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]);

        return $this->json($this->view($domain));
    }

    #[Op('DELETE', '/domains/{domainId}', 'deleteDomain', 'domain.manage')]
    public function delete(string $domainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId);

        return $this->planOrJob(
            $request,
            new Plan('domain.delete', [['plan.delete_domain', ['hostname' => $domain->getHostname()]]], true),
            fn () => $this->jobs->enqueue('domain.delete', $user, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]),
        );
    }

    #[Op('POST', '/domains/{domainId}/verify', 'verifyDomain', 'domain.manage')]
    public function verify(string $domainId, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId);
        $domain->isVerified() && throw ProblemException::conflict('domain.already_verified');
        $domain->isVerificationPending() || $domain->restartVerification(); // failed: a new 7-day window
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('domain.verify', $user, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]));
    }

    private function query(): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('d')->from(Domain::class, 'd');
    }

    /** @return array{items: list<mixed>, total: int, page: int, perPage: int} */
    private function page(Request $request, QueryBuilder $qb): array
    {
        return Page::from($request)->query($qb, 'd', ['d.hostname'], self::SORTABLE, 'hostname', $this->view(...));
    }

    /** @throws ProblemException 422 domain.service_invalid */
    private function service(Environment $environment, string $id): Service
    {
        $service = $this->em->find(Service::class, $id);

        return $service !== null && $service->getEnvironment()->getId() === $environment->getId() && !$service->isDatabase()
            ? $service : throw new ProblemException(422, 'domain.service_invalid');
    }

    /** @return array<string, mixed> */
    private function view(Domain $domain): array
    {
        return $domain->toArray($this->dnsTarget->describe());
    }
}
