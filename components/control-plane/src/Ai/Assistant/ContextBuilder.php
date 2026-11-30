<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\User;
use App\Security\Visibility;
use Doctrine\ORM\QueryBuilder;
use App\Entity\Finding;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Collects the bounded, scrubbed context of a question. Callers have already checked that the person may read what is asked for
 * (membership, `service.logs`, support grant): this class only loads, bounds and scrubs.
 * Bounds: at most `$lines` log lines (1000), 5 deployments, 20 services; every line is cut and scrubbed (`LogScrubber`), IPs masked for customers.
 */
final readonly class ContextBuilder
{
    public const MAX_LINES = 1000;

    public function __construct(private EntityManagerInterface $em, private Cells $cells)
    {
    }

    public function forService(Context $context, Service $service, int $lines, bool $operator, bool $withLogs = true): void
    {
        $mask = !$operator;
        $context->fact('Service: '.LogScrubber::scrub($service->getName(), false).' (kind '.$service->getKind().', status '.$service->getStatus().')');
        $health = $service->healthArray();
        $context->fact('Health: '.($health['status'] ?? 'unknown').(isset($health['state']) ? ', state '.$health['state'] : '').(isset($health['restarts']) ? ', restarts '.$health['restarts'] : ''));
        $diagnosis = $service->getDiagnosis();
        is_array($diagnosis) && isset($diagnosis['state']) && $context->fact('Platform diagnosis: '.$diagnosis['state']);
        foreach ($this->em->getRepository(Deployment::class)->findBy(['service' => $service], ['createdAt' => 'DESC'], 5) as $deployment) {
            $context->fact('Deployment '.$deployment->getCreatedAt()->format('Y-m-d H:i').' UTC: '.$deployment->getStatus().($deployment->getRef() === null ? '' : ', ref '.LogScrubber::scrub($deployment->getRef(), $mask)));
        }
        if (!$withLogs || in_array($service->getStatus(), ['provisioning', 'deleting'], true) || $service->getEnvironment()->getStatus() === 'provisioning') {
            return;
        }
        try {
            $result = $this->cells->call($service, 'workload.logs', ['lines' => max(10, min($lines, self::MAX_LINES))]);
        } catch (NexusdException) {
            $context->fact('Logs: not available right now');

            return;
        }
        foreach (array_slice((array) ($result['lines'] ?? []), -$lines) as $line) {
            is_array($line) && is_string($line['text'] ?? null) && $context->line('service:logs', is_string($line['time'] ?? null) ? $line['time'] : null, LogScrubber::scrub($line['text'], $mask));
        }
    }

    /** What a person pointed at with `@`: facts only (no logs, never a secret); the caller has already checked that they may read it */
    public function forMention(Context $context, string $type, Project|Environment|Service|Domain $entity, bool $operator): void
    {
        $name = static fn (string $s): string => LogScrubber::scrub($s, false);
        if ($entity instanceof Project) {
            $context->fact('Project '.$name($entity->getName()).': status '.$entity->getStatus());
            foreach ($this->em->getRepository(Environment::class)->findBy(['project' => $entity], ['createdAt' => 'ASC'], 10) as $environment) {
                $context->fact('Environment '.$name($environment->getName()).' of project '.$name($entity->getName()).': '.$environment->getKind().', '.$environment->getStatus());
            }
        } elseif ($entity instanceof Environment) {
            $context->fact('Environment '.$name($entity->getName()).' (project '.$name($entity->getProject()->getName()).', kind '.$entity->getKind().', status '.$entity->getStatus().')');
            foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $entity], ['name' => 'ASC'], 20) as $service) {
                $context->fact('Service '.$name($service->getName()).': '.$service->getKind().', '.$service->getStatus().', health '.($service->healthArray()['status'] ?? 'unknown'));
            }
        } elseif ($entity instanceof Domain) {
            $context->fact('Domain '.$name($entity->getHostname()).': verification '.$entity->getVerificationStatus().', certificate '.$entity->getCertificate().($entity->getService() === null ? '' : ', points to service '.$name($entity->getService()->getName())));
        } else {
            $this->forService($context, $entity, 10, $operator, false);
            $type === 'database' && $context->fact('This service is a database.');
        }
    }

    /** The person's own landscape in numbers (only what they may see): counts and the names of what is not running; bounded */
    public function forOverview(Context $context, User $user): void
    {
        $count = static fn (QueryBuilder $qb): int => (int) $qb->getQuery()->getSingleScalarResult();
        $context->fact('Your projects: '.$count(Visibility::projects($this->em->createQueryBuilder()->select('COUNT(p.id)')->from(Project::class, 'p'), 'p', $user)));
        $context->fact('Your environments: '.$count(Visibility::environments($this->em->createQueryBuilder()->select('COUNT(e.id)')->from(Environment::class, 'e'), 'e', $user)));
        $states = Visibility::environments($this->em->createQueryBuilder()->select('s.status AS status, COUNT(s.id) AS n')->from(Service::class, 's')->join('s.environment', 'e'), 'e', $user)->groupBy('s.status')->getQuery()->getArrayResult();
        $context->fact('Your services: '.($states === [] ? 'none' : implode(', ', array_map(static fn (array $r) => $r['status'].' '.$r['n'], $states))));
        $projects = Visibility::projects($this->em->createQueryBuilder()->select('p')->from(Project::class, 'p'), 'p', $user)->orderBy('p.name')->setMaxResults(15)->getQuery()->getResult();
        $projects === [] || $context->fact('Project names: '.implode(', ', array_map(static fn (Project $p) => LogScrubber::scrub($p->getName(), false), $projects)));
        $attention = Visibility::environments($this->em->createQueryBuilder()->select('s')->from(Service::class, 's')->join('s.environment', 'e'), 'e', $user)->andWhere('s.status IN (:bad)')->setParameter('bad', ['error', 'failed', 'crashed', 'degraded', 'unhealthy'])->orderBy('s.name')->setMaxResults(10)->getQuery()->getResult();
        foreach ($attention as $service) {
            $context->fact('Service '.LogScrubber::scrub($service->getName(), false).' needs attention: '.$service->getStatus().', health '.($service->healthArray()['status'] ?? 'unknown'));
        }
    }

    public function forJob(Context $context, Job $job): void
    {
        $data = $job->toArray();
        $context->fact('Job '.$job->getType().': status '.$data['status'].', attempts '.$data['attempts']);
        if ($data['error'] !== null) {
            $context->fact('Job error code: '.LogScrubber::scrub((string) $data['error']['code'], false));
            $params = (array) $data['error']['params'];
            $params === [] || $context->fact('Job error parameters: '.LogScrubber::scrub((string) json_encode($params, JSON_UNESCAPED_UNICODE), false));
        }
    }

    public function forSubscription(Context $context, Subscription $subscription): void
    {
        $context->fact('Subscription: '.LogScrubber::scrub($subscription->getName(), false).' (plan '.$subscription->getPlan()->getName().', status '.$subscription->getStatus().')');
        $services = $this->em->createQuery('SELECT s FROM '.Service::class.' s JOIN s.environment e JOIN e.project p WHERE p.subscription = :sub ORDER BY s.name')->setParameter('sub', $subscription)->setMaxResults(20)->getResult();
        foreach ($services as $service) {
            $context->fact('Service '.LogScrubber::scrub($service->getName(), false).': '.$service->getStatus().', health '.($service->healthArray()['status'] ?? 'unknown'));
        }
    }

    /** Aggregates only: open findings per severity and the filters of the view */
    public function forWorld(Context $context, ?array $filters): void
    {
        $rows = $this->em->createQuery('SELECT f.severity AS severity, COUNT(f.id) AS n FROM '.Finding::class.' f WHERE f.status = :open GROUP BY f.severity')->setParameter('open', 'open')->getArrayResult();
        $context->fact('Open findings: '.($rows === [] ? 'none' : implode(', ', array_map(static fn (array $r) => $r['severity'].' '.$r['n'], $rows))));
        foreach (array_slice((array) $filters, 0, 10, true) as $key => $value) {
            is_string($key) && is_scalar($value) && $context->fact('View filter '.LogScrubber::scrub($key, false).': '.LogScrubber::scrub((string) $value, false));
        }
    }
}
