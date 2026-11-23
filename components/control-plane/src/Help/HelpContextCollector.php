<?php

declare(strict_types=1);

namespace App\Help;

use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Gathers the technical context of a help request. Operators see it, customers never. All values are data, not instructions. */
final readonly class HelpContextCollector
{
    private const LOG_LINES = 50;
    private const LOG_LINE_MAX = 500;

    public function __construct(private EntityManagerInterface $em, private Cells $cells)
    {
    }

    /** @return array<string, mixed> */
    public function collect(Subscription $subscription, ?Service $service, ?string $userAgent, string $locale): array
    {
        $deployments = $service === null ? [] : $this->em->getRepository(Deployment::class)->findBy(['service' => $service], ['createdAt' => 'DESC', 'id' => 'DESC'], 3);
        $domains = $service !== null
            ? $this->em->getRepository(Domain::class)->findBy(['service' => $service])
            : $this->em->createQuery('SELECT d FROM '.Domain::class.' d JOIN d.environment e JOIN e.project p WHERE p.subscription = :s')->setParameter('s', $subscription)->getResult();

        return [
            'service' => $service === null ? null : ['id' => $service->getId(), 'name' => $service->getName(), 'kind' => $service->getKind(), 'status' => $service->getStatus()],
            'deployments' => array_map(static fn (Deployment $d) => $d->toArray(), $deployments),
            'jobErrors' => $this->jobErrors($subscription),
            'logs' => $service === null ? [] : $this->logs($service),
            'domains' => array_map(static fn (Domain $d) => ['hostname' => $d->getHostname(), 'certificate' => $d->getCertificate(), 'verification' => $d->getVerificationStatus()], $domains),
            'userAgent' => $userAgent === null ? null : mb_substr($userAgent, 0, 300),
            'locale' => $locale,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function jobErrors(Subscription $subscription): array
    {
        $jobs = $this->em->createQueryBuilder()
            ->select('j')->from(Job::class, 'j')
            ->where('j.subscriptionId = :s AND j.errorCode IS NOT NULL')->setParameter('s', $subscription->getId())
            ->orderBy('j.createdAt', 'DESC')->addOrderBy('j.id', 'DESC')->setMaxResults(5)
            ->getQuery()->getResult();

        return array_map(static fn (Job $j) => $j->toArray(), $jobs);
    }

    /** @return list<string> "<time> <stream> <text>", newest last */
    private function logs(Service $service): array
    {
        try {
            $result = $this->cells->call($service, 'workload.logs', ['lines' => self::LOG_LINES]);
        } catch (NexusdException) {
            return [];
        }

        return array_values(array_map(
            static fn (array $l): string => mb_substr(sprintf('%s %s %s', $l['time'] ?? '', $l['stream'] ?? '', $l['text'] ?? ''), 0, self::LOG_LINE_MAX),
            array_slice($result['lines'] ?? [], -self::LOG_LINES),
        ));
    }
}
