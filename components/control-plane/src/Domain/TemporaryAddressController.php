<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\User;
use App\Project\Environments;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Temporary addresses `<name>.<server domain>` (Tag `Domains`, ADR-0019): issue for a service, change or clear the expiry. */
final class TemporaryAddressController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly TemporaryAddresses $addresses,
        private readonly DnsTarget $dnsTarget,
        private readonly Audit $audit,
    ) {
    }

    #[Op('POST', '/services/{serviceId}/temporary-addresses', 'issueTemporaryAddress', 'domain.manage')]
    public function issue(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        Environments::assertUsable($service->getEnvironment());
        $body = Body::from($request);
        $domain = $this->addresses->issue($service, $body->optionalString('serverDomainId', 1, 26), $body->optionalString('label', 1, 80), $this->time($body, 'expiresAt'), $user);
        $this->audit->record($user->getEmail(), 'domain.temporary_issued', $domain->getHostname(), ['domainId' => $domain->getId(), 'serviceId' => $service->getId(), 'expiresAt' => \App\Entity\Wire::iso($domain->getExpiresAt())], $service->getSubscription());

        return $this->json($domain->toArray($this->dnsTarget->describe()), 201);
    }

    #[Op('POST', '/domains/{domainId}/extend', 'extendTemporaryAddress', 'domain.manage')]
    public function extend(string $domainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId);
        $body = Body::from($request);
        $body->has('expiresAt') || throw ProblemException::invalid('expiresAt', 'required (a time, or null for no expiry)');
        $this->addresses->extend($domain, $this->time($body, 'expiresAt'));
        $this->audit->record($user->getEmail(), 'domain.temporary_extended', $domain->getHostname(), ['domainId' => $domain->getId()], $domain->getSubscription());

        return $this->json($domain->toArray($this->dnsTarget->describe()));
    }

    private function time(Body $body, string $key): ?\DateTimeImmutable
    {
        $value = $body->optionalString($key, 1, 40);
        if ($value === null) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            throw ProblemException::invalid($key, 'RFC 3339 time');
        }
    }
}
