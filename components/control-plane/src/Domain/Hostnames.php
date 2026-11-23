<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Hostname rules: syntax, reserved names, and the platform addresses handed out per service. */
final readonly class Hostnames
{
    public function __construct(
        private EntityManagerInterface $em,
        private HostnamePolicy $policy,
        #[Autowire('%env(NEXUS_BASE_DOMAIN)%')]
        private string $baseDomain,
    ) {
    }

    /** @throws ProblemException 422 validation.failed|domain.reserved, 409 domain.exists */
    public function normalizeForUser(string $hostname): string
    {
        $hostname = mb_strtolower(rtrim(trim($hostname), '.'));
        $this->policy->isReserved($hostname) && throw new ProblemException(422, 'domain.reserved');
        preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $hostname) === 1 || throw ProblemException::invalid('hostname', 'valid DNS name');
        $this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]) !== null && throw ProblemException::conflict('domain.exists');

        return $hostname;
    }

    /** `<service>.<subscription>.<base domain>`: the platform address of a service (verified without proof) */
    public function platformAddress(Service $service): string
    {
        return $service->getName().'.'.$service->getSubscription()->getSlug().'.'.$this->baseDomain;
    }
}
