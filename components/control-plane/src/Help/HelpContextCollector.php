<?php

declare(strict_types=1);

namespace App\Help;

use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Project;
use App\Entity\Site;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Gathers the technical context of a help request. Operators see it, customers never. All values are data, not instructions. */
final readonly class HelpContextCollector
{
    private const LOG_LINES = 50;
    private const LOG_LINE_MAX = 500;

    public function __construct(private EntityManagerInterface $em, private NexusdClientInterface $nexusd)
    {
    }

    /** @return array<string, mixed> */
    public function collect(Project $project, ?Site $site, ?string $userAgent, string $locale): array
    {
        $deployments = $site?->getDeployments()->slice(0, 3) ?? [];
        $domains = $site ? $site->getDomains()->toArray() : $project->getDomains()->toArray();

        return [
            'site' => $site === null ? null : ['id' => $site->getId(), 'name' => $site->getName(), 'runtime' => $site->getRuntime()->value, 'status' => $site->getStatus()],
            'deployments' => array_map(static fn (Deployment $d) => $d->toArray(), array_values($deployments)),
            'jobErrors' => $this->jobErrors($project),
            'logs' => $this->logs($project),
            'domains' => array_map(static fn (Domain $d) => [
                'hostname' => $d->getHostname(),
                'certificate' => $d->getCertificate(),
                'verification' => $d->getVerificationStatus(),
            ], array_values($domains)),
            'userAgent' => $userAgent === null ? null : mb_substr($userAgent, 0, 300),
            'locale' => $locale,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function jobErrors(Project $project): array
    {
        $jobs = $this->em->createQueryBuilder()
            ->select('j')->from(Job::class, 'j')
            ->where('j.projectId = :p AND j.errorCode IS NOT NULL')
            ->setParameter('p', $project->getId())
            ->orderBy('j.createdAt', 'DESC')->addOrderBy('j.id', 'DESC')
            ->setMaxResults(5)
            ->getQuery()->getResult();

        return array_map(static fn (Job $j) => ['type' => $j->getType()] + $j->toArray(), $jobs);
    }

    /** @return list<string> "<time> <stream> <text>", newest last */
    private function logs(Project $project): array
    {
        try {
            $result = $this->nexusd->call('workload.logs', ['cell' => $project->getSlug(), 'lines' => self::LOG_LINES]);
        } catch (NexusdException) {
            return [];
        }

        return array_values(array_map(
            static fn (array $l): string => mb_substr(sprintf('%s %s %s', $l['time'] ?? '', $l['stream'] ?? '', $l['text'] ?? ''), 0, self::LOG_LINE_MAX),
            array_slice($result['lines'] ?? [], -self::LOG_LINES),
        ));
    }
}
