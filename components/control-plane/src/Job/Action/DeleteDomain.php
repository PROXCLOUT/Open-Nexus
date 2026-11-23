<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Domain;
use App\Entity\Job;
use App\Nexusd\NexusdClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'domain.delete')]
final class DeleteDomain extends AbstractAction
{
    public function __construct(EntityManagerInterface $em, private readonly NexusdClientInterface $nexusd)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        self::idempotent(fn () => $this->nexusd->call('route.delete', ['host' => $job->getTarget()], self::requestId($job, 'route.delete')));
        if ($domain = $this->em->find(Domain::class, $job->getPayload()['domainId'])) {
            $this->em->remove($domain);
            $this->em->flush();
        }
    }
}
