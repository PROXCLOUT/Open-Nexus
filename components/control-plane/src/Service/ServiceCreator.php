<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Catalog\Catalog;
use App\Domain\Hostnames;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;

/** Creates a service with its platform address and enqueues `service.create` (first deployment or database setup). */
final readonly class ServiceCreator
{
    public function __construct(
        private EntityManagerInterface $em,
        private Usage $usage,
        private EnvStore $env,
        private Hostnames $hostnames,
        private JobQueue $jobs,
    ) {
    }

    /**
     * @param array{kind: string, spec: array<string, mixed>, secrets: array<string, string>} $parsed see ServiceSpec::parse
     *
     * @throws ProblemException 409 service.exists|limit.exceeded
     */
    public function create(Subscription $subscription, string $name, array $parsed, User|string $actor): Job
    {
        preg_match(ServiceSpec::NAME_PATTERN, $name) === 1 || throw ProblemException::invalid('name', ServiceSpec::NAME_PATTERN);
        $this->em->getRepository(Service::class)->findOneBy(['subscription' => $subscription, 'name' => $name]) !== null && throw ProblemException::conflict('service.exists');

        $kind = $parsed['kind'];
        $databases = $kind === 'database' ? 1 : ($kind === 'catalog' ? (int) Catalog::find($parsed['spec']['catalogId'])['databases'] : 0);
        $kind === 'database' || $this->usage->assertRoom($subscription, 'maxServices');
        $databases > 0 && $this->usage->assertRoom($subscription, 'maxDatabases', $databases);

        $service = new Service($subscription, $name, $kind, $parsed['spec']);
        $this->em->persist($service);
        foreach ($parsed['secrets'] as $input => $value) {
            $this->env->setManaged($service, EnvStore::catalogKey($input), $value, true);
        }
        if ($kind !== 'database') {
            $hostname = $this->hostnames->platformAddress($service);
            $this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]) === null && $this->em->persist(new Domain($subscription, $hostname, $service, true));
        }
        $this->em->flush();

        return $this->jobs->enqueue('service.create', $actor, $subscription->getSlug().'/'.$name, ['serviceId' => $service->getId()], $subscription, ['type' => 'service', 'id' => $service->getId()]);
    }
}
