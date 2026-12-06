<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Domain\TemporaryAddresses;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Job\JobQueue;
use App\Store\StoreCatalog;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;

/** Creates a service with its platform address and enqueues `service.create` (first deployment or database setup). */
final readonly class ServiceCreator
{
    public function __construct(
        private EntityManagerInterface $em,
        private Usage $usage,
        private EnvStore $env,
        private TemporaryAddresses $addresses,
        private JobQueue $jobs,
        private StoreCatalog $store,
        private \App\Module\Modules $modules,
    ) {
    }

    /**
     * @param array{kind: string, spec: array<string, mixed>, secrets: array<string, string>} $parsed see ServiceSpec::parse
     *
     * @throws ProblemException 409 service.exists|limit.exceeded
     */
    public function create(Environment $environment, string $name, array $parsed, User|string $actor): Job
    {
        preg_match(ServiceSpec::NAME_PATTERN, $name) === 1 || throw ProblemException::invalid('name', ServiceSpec::NAME_PATTERN);
        $this->em->getRepository(Service::class)->findOneBy(['environment' => $environment, 'name' => $name]) !== null && throw ProblemException::conflict('service.exists');

        $kind = $parsed['kind'];
        // container services (an app, or a template that runs an image) are a module: switched off, no new ones; existing ones keep running (HP-10)
        ($kind === 'app' || isset($parsed['spec']['image'])) && $this->modules->require(\App\Module\Modules::CONTAINERS);
        $databases = $kind === 'database' ? 1 : ($kind === 'catalog' ? (int) ($this->store->template($parsed['spec']['catalogId'])['databases'] ?? 0) : 0);
        $kind === 'database' || $this->usage->assertRoom($environment, 'maxServices');
        $databases > 0 && $this->usage->assertRoom($environment, 'maxDatabases', $databases);

        $service = new Service($environment, $name, $kind, $parsed['spec']);
        $this->em->persist($service);
        foreach ($parsed['secrets'] as $input => $value) {
            $this->env->setManaged($service, EnvStore::catalogKey($input), $value, true);
        }
        // an image service gets no public address by itself: its panel is a restricted route that an operator or customer connects on purpose (ADR-0028)
        if ($kind !== 'database' && !isset($parsed['spec']['image'])) {
            $this->em->persist($this->addresses->automatic($service)); // a temporary address on the default server domain of the node, else the old platform address
        }
        $this->em->flush();

        return $this->jobs->enqueue('service.create', $actor, $environment->cellId().'/'.$service->getWorkload(), ['serviceId' => $service->getId()], $environment, ['type' => 'service', 'id' => $service->getId()]);
    }
}
