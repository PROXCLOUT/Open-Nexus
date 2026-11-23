<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Entity\Site;
use App\Nexusd\NexusdClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'site.delete')]
final class DeleteSite extends AbstractAction
{
    public function __construct(EntityManagerInterface $em, private readonly NexusdClientInterface $nexusd)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $site = $this->em->find(Site::class, $job->getPayload()['siteId']);
        if ($site === null) {
            return;
        }
        foreach ($site->getDomains() as $domain) {
            self::idempotent(fn () => $this->nexusd->call('route.delete', ['host' => $domain->getHostname()], self::requestId($job, 'rd:'.$domain->getId())));
        }
        $this->em->remove($site);
        $this->em->flush();
    }
}
