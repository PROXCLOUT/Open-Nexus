<?php

declare(strict_types=1);

namespace App\Project;

use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\Project;
use App\Entity\Runtime;
use App\Entity\Site;
use App\Job\JobQueue;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SiteCreator
{
    public function __construct(
        private EntityManagerInterface $em,
        private JobQueue $jobs,
        private string $baseDomain,
    ) {
    }

    /** Creates the site plus a default address `<site>.<project>.<base domain>`. */
    public function create(Project $project, string $actor, string $name, Runtime $runtime, ?string $gitUrl, ?string $branch): Site
    {
        $host = sprintf('%s.%s.%s', SlugGenerator::slugify($name, 40), substr($project->getSlug(), 2), $this->baseDomain);
        if ($this->em->getRepository(Domain::class)->findOneBy(['hostname' => $host])) {
            throw new ProblemException(409, 'site.exists', ['name' => $name]);
        }

        $site = new Site($project, $name, $runtime, $gitUrl, $branch ?? 'main');
        $domain = new Domain($project, $site, $host);
        $domain->markVerified(); // our own address, nothing to prove
        $this->em->persist($site);
        $this->em->persist($domain);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) { // lost a race against the check above
            throw new ProblemException(409, 'site.exists', ['name' => $name]);
        }
        $this->em->refresh($site);
        $this->jobs->enqueue('domain.attach', $project, $actor, $host, ['domainId' => $domain->getId()]);

        return $site;
    }
}
