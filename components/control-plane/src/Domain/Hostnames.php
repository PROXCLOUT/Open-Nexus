<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\Service;
use App\Project\Projects;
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
        foreach ($this->em->getRepository(\App\Entity\ServerDomain::class)->findAll() as $serverDomain) { // below a server domain only the platform hands out names (temporary addresses)
            ($hostname === $serverDomain->getHostname() || $serverDomain->covers($hostname)) && throw new ProblemException(422, 'domain.reserved');
        }
        preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $hostname) === 1 || throw ProblemException::invalid('hostname', 'valid DNS name');
        $this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]) !== null && throw ProblemException::conflict('domain.exists');

        return $hostname;
    }

    /**
     * The platform address of a service (verified without proof): `<service>.<project>.<base domain>`, for staging and preview
     * `<service>.<environment>.<project>.<base domain>`; a taken name gets the start of the service id.
     */
    public function platformAddress(Service $service): string
    {
        $environment = $service->getEnvironment();
        $labels = [$service->getName(), ...($environment->isProduction() ? [] : [Projects::slugify($environment->getName(), 20)]), $environment->getProject()->getSlug()];
        $hostname = implode('.', $labels).'.'.$this->baseDomain;
        if ($this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]) !== null) {
            $labels[0] = substr($service->getName(), 0, 50).'-'.strtolower(substr($service->getId(), -6));
            $hostname = implode('.', $labels).'.'.$this->baseDomain;
        }

        return $hostname;
    }
}
