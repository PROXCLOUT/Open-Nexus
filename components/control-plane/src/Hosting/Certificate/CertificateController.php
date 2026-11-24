<?php

declare(strict_types=1);

namespace App\Hosting\Certificate;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Certificate;
use App\Entity\DnsZone;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Hosting\Ingress\IngressSettings;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class CertificateController extends ApiController
{
    private const HOST = '/^(\*\.)?[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Cells $cells,
        private readonly JobQueue $jobs,
        private readonly CertificateSync $sync,
        private readonly IngressSettings $ingress,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/certificates', 'listCertificates', 'certificate.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = Visibility::subscriptions($this->em->createQueryBuilder()->select('c')->from(Certificate::class, 'c')->join('c.subscription', 's'), 's', $user);
        Filters::apply($qb, $request, ['subscriptionId' => 's.id', 'customerId' => 'IDENTITY(s.customer)', 'environmentId' => 'IDENTITY(c.environment)', 'status' => 'c.status', 'issuer' => 'c.issuer']);
        if (is_string($before = $request->query->get('expiresBefore'))) {
            try {
                $qb->andWhere('c.notAfter IS NOT NULL AND c.notAfter < :before')->setParameter('before', new \DateTimeImmutable($before));
            } catch (\Exception) {
                throw ProblemException::invalid('expiresBefore', 'RFC 3339 time');
            }
        }

        return $this->json(Page::from($request)->query($qb, 'c', ['c.hostname'], ['hostname' => 'c.hostname', 'notAfter' => 'c.notAfter', 'status' => 'c.status'], 'hostname', $this->view(...)));
    }

    #[Op('POST', '/certificates', 'createCertificate', 'certificate.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        [$hostname, $wildcard] = $this->hostname($b->string('hostname', 3, 253), $b->optionalBool('wildcard') ?? false);
        $issuer = $b->optionalString('issuer') ?? 'letsencrypt';
        in_array($issuer, ['letsencrypt', 'letsencrypt-staging'], true) || throw ProblemException::invalid('issuer', 'letsencrypt or letsencrypt-staging');
        $challenge = $b->optionalString('challenge');
        $challenge === null || in_array($challenge, ['http-01', 'dns-01'], true) || throw ProblemException::invalid('challenge', 'http-01 or dns-01');
        $environment = $this->environment($b->optionalString('environmentId', 1, 26), $hostname);
        $domain = $this->verifiedDomain($environment, $hostname);

        if ($wildcard) {
            $challenge ??= 'dns-01';
            $challenge === 'dns-01' && $this->hasZone($environment, ltrim($hostname, '*.')) || throw new ProblemException(422, 'certificate.wildcard_requires_dns01');
        }
        $challenge === 'http-01' && $this->ingress->mode() === 'tunnel' && throw new ProblemException(422, 'certificate.challenge_unavailable');
        $this->em->getRepository(Certificate::class)->findOneBy(['hostname' => $hostname]) === null || throw ProblemException::conflict('certificate.exists');

        $certificate = new Certificate($environment->getSubscription(), $hostname, $issuer, $challenge, $wildcard, $b->optionalBool('autoRenew') ?? true, $environment);
        $this->em->persist($certificate);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('certificate.issue', $user, $hostname, ['certificateId' => $certificate->getId()], $certificate, ['type' => 'certificate', 'id' => $certificate->getId()]));
    }

    #[Op('POST', '/certificates/custom', 'uploadCustomCertificate', 'certificate.manage')]
    public function upload(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        [$hostname, $wildcard] = $this->hostname($b->string('hostname', 3, 253), false);
        $issuer = $b->optionalString('issuer') ?? 'custom';
        in_array($issuer, ['custom', 'cloudflare-origin'], true) || throw ProblemException::invalid('issuer', 'custom or cloudflare-origin');
        $environment = $this->environment($b->optionalString('environmentId', 1, 26), $hostname);
        $this->verifiedDomain($environment, $hostname);
        $pem = $b->string('certificatePem', 1, 65536);
        $key = $b->string('privateKeyPem', 1, 16384);

        $info = CertificatePem::check($hostname, $pem, $key, $issuer);
        $existing = $this->em->getRepository(Certificate::class)->findOneBy(['hostname' => $hostname]);
        $existing === null || $existing->isCustom() && $existing->customerId() === $environment->customerId() || throw ProblemException::conflict('certificate.exists');

        $result = HostingErrors::guard(fn () => $this->cells->client($environment)->call('edge.cert.custom.set', ['host' => $hostname, 'certPem' => $pem, 'keyPem' => $key, 'issuer' => $issuer]));
        $certificate = $existing ?? new Certificate($environment->getSubscription(), $hostname, $issuer, null, $wildcard, false, $environment);
        $certificate->change($issuer, null, false);
        $notAfter = isset($result['notAfter']) ? new \DateTimeImmutable((string) $result['notAfter']) : $info['notAfter'];
        $certificate->record('issued', $info['notBefore'], $notAfter);
        $certificate->attempt();
        $existing === null && $this->em->persist($certificate);
        $this->em->flush();
        // the key and the PEM text never go to the audit chain: only the fingerprint
        $this->audit->record($user->getEmail(), 'certificate.upload', $hostname, ['certificateId' => $certificate->getId(), 'issuer' => $issuer, 'fingerprint' => $info['fingerprint'], 'projectId' => $environment->projectId()], $certificate->getSubscription());

        return $this->json($this->view($certificate), 201);
    }

    #[Op('GET', '/certificates/{certificateId}', 'getCertificate', 'certificate.read')]
    public function show(string $certificateId): JsonResponse
    {
        $certificate = $this->access->load(Certificate::class, $certificateId);
        $certificate->isCustom() || $this->sync->tryRefresh($certificate);

        return $this->json($this->view($certificate));
    }

    #[Op('PATCH', '/certificates/{certificateId}', 'updateCertificate', 'certificate.manage')]
    public function update(string $certificateId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $certificate = $this->access->load(Certificate::class, $certificateId);
        $b = Body::from($request);
        $issuer = $b->optionalString('issuer');
        $challenge = $b->optionalString('challenge');
        $issuer === null || in_array($issuer, ['letsencrypt', 'letsencrypt-staging'], true) || throw ProblemException::invalid('issuer', 'letsencrypt or letsencrypt-staging');
        $challenge === null || in_array($challenge, ['http-01', 'dns-01'], true) || throw ProblemException::invalid('challenge', 'http-01 or dns-01');
        $certificate->isCustom() && ($issuer !== null || $challenge !== null) && throw ProblemException::conflict('certificate.not_renewable');
        $certificate->isWildcard() && $challenge === 'http-01' && throw new ProblemException(422, 'certificate.wildcard_requires_dns01');
        $challenge === 'http-01' && $this->ingress->mode() === 'tunnel' && throw new ProblemException(422, 'certificate.challenge_unavailable');

        $reissue = $issuer !== null && $issuer !== $certificate->getIssuer() || $challenge !== null && $challenge !== $certificate->getChallenge();
        $certificate->change($issuer, $challenge, $b->optionalBool('autoRenew'));
        $this->em->flush();
        $reissue && $this->jobs->enqueue('certificate.issue', $user, $certificate->getHostname(), ['certificateId' => $certificate->getId()], $certificate, ['type' => 'certificate', 'id' => $certificate->getId()]);

        return $this->json($this->view($certificate));
    }

    #[Op('DELETE', '/certificates/{certificateId}', 'deleteCertificate', 'certificate.manage')]
    public function delete(string $certificateId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $certificate = $this->access->load(Certificate::class, $certificateId);
        $steps = [['plan.certificate_delete', ['hostname' => $certificate->getHostname()]]];
        $domain = $this->domainOf($certificate);
        $domain?->getService() === null || $steps[] = ['plan.certificate_reissue', ['hostname' => $certificate->getHostname()]];
        $certificate->isCustom() && $steps[] = ['plan.certificate_key_deleted', ['hostname' => $certificate->getHostname()]];

        return $this->planOrJob(
            $request,
            new Plan('certificate.delete', $steps, true),
            fn () => $this->jobs->enqueue('certificate.delete', $user, $certificate->getHostname(), ['certificateId' => $certificate->getId()], $certificate, ['type' => 'certificate', 'id' => $certificate->getId()]),
        );
    }

    #[Op('POST', '/certificates/{certificateId}/renew', 'renewCertificate', 'certificate.manage')]
    public function renew(string $certificateId, #[CurrentUser] User $user): JsonResponse
    {
        $certificate = $this->access->load(Certificate::class, $certificateId);
        $certificate->isCustom() && throw ProblemException::conflict('certificate.not_renewable');
        $next = $certificate->getNextAttemptAt();
        if ($certificate->getLastErrorCode() === 'rate_limited' && $next !== null && $next > new \DateTimeImmutable()) {
            throw new ProblemException(429, 'certificate.rate_limited', ['retryAfter' => $next->getTimestamp() - time()]);
        }

        return $this->accepted($this->jobs->enqueue('certificate.renew', $user, $certificate->getHostname(), ['certificateId' => $certificate->getId()], $certificate, ['type' => 'certificate', 'id' => $certificate->getId()]));
    }

    /** @return array{string, bool} hostname (lower case) and wildcard flag */
    private function hostname(string $input, bool $wildcard): array
    {
        $host = strtolower(rtrim($input, '.'));
        $wildcard && !str_starts_with($host, '*.') && $host = '*.'.$host;
        preg_match(self::HOST, $host) === 1 || throw ProblemException::invalid('hostname', 'hostname');

        return [$host, str_starts_with($host, '*.')];
    }

    /** The environment from the request or, without one, the one of the domain that carries the hostname */
    private function environment(?string $id, string $hostname): Environment
    {
        if ($id !== null) {
            return $this->access->load(Environment::class, $id, 'certificate.manage');
        }
        $domain = $this->em->getRepository(Domain::class)->findOneBy(['hostname' => ltrim($hostname, '*.')]);
        $domain === null && throw ProblemException::invalid('environmentId', 'required');

        return $this->access->load(Environment::class, $domain->getEnvironment()->getId(), 'certificate.manage');
    }

    /** @throws ProblemException 409 certificate.domain_unverified */
    private function verifiedDomain(Environment $environment, string $hostname): Domain
    {
        $base = ltrim($hostname, '*.');
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            if ($domain->customerId() === $environment->customerId() && $domain->isVerified() && ($domain->getHostname() === $base || str_starts_with($hostname, '*.') && str_ends_with($domain->getHostname(), '.'.$base))) {
                return $domain;
            }
        }

        throw ProblemException::conflict('certificate.domain_unverified');
    }

    private function hasZone(Environment $environment, string $base): bool
    {
        foreach ($this->em->getRepository(DnsZone::class)->findAll() as $zone) {
            if ($zone->customerId() === $environment->customerId() && ($base === $zone->getDomain() || str_ends_with($base, '.'.$zone->getDomain()))) {
                return true;
            }
        }

        return false;
    }

    private function domainOf(Certificate $certificate): ?Domain
    {
        return $this->em->getRepository(Domain::class)->findOneBy(['hostname' => ltrim($certificate->getHostname(), '*.')]);
    }

    /** @return array<string, mixed> */
    private function view(Certificate $certificate): array
    {
        return $certificate->toArray($this->domainOf($certificate)?->getId(), $this->access->permissions($certificate, ['certificate.']));
    }
}
