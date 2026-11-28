<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Backup;
use App\Entity\Deployment;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\EnvVar;
use App\Entity\ExtensionInstallation;
use App\Entity\HelpRequest;
use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\Webhook;
use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;

/** Removes the rows of purged environments and projects (the cells are gone in nexusd by then). */
final readonly class Removal
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function environment(Environment $environment): void
    {
        $services = 'SELECT s.id FROM '.Service::class.' s WHERE s.environment = :e';
        foreach ([
            'DELETE '.Deployment::class.' x WHERE x.service IN ('.$services.')',
            'DELETE '.EnvVar::class.' x WHERE x.service IN ('.$services.')',
            'DELETE '.\App\Entity\EnvironmentVar::class.' x WHERE x.environment = :e',
            'DELETE '.Domain::class.' x WHERE x.environment = :e',
            'DELETE '.Backup::class.' x WHERE x.environment = :e',
            'DELETE '.Service::class.' x WHERE x.environment = :e',
        ] as $dql) {
            $this->em->createQuery($dql)->setParameter('e', $environment)->execute();
        }
        $this->em->remove($environment);
        $this->em->flush();
    }

    public function project(Project $project): void
    {
        foreach ($this->em->getRepository(Environment::class)->findBy(['project' => $project]) as $environment) {
            $this->environment($environment);
        }
        $this->em->createQuery('DELETE '.ExtensionInstallation::class.' x WHERE x.project = :p')->setParameter('p', $project)->execute();
        $this->em->remove($project);
        $this->em->flush();
    }

    /** A deleted subscription goes with its last project. */
    public function subscription(Subscription $subscription): void
    {
        foreach ([HelpRequest::class => 'x.subscription = :s', Membership::class => 'x.subscription = :s'] as $class => $where) {
            $this->em->createQuery('DELETE '.$class.' x WHERE '.$where)->setParameter('s', $subscription)->execute();
        }
        $this->em->createQuery('DELETE '.Webhook::class.' w WHERE w.subscriptionId = :id')->setParameter('id', $subscription->getId())->execute();
        $this->em->remove($subscription);
        $this->em->flush();
    }
}
