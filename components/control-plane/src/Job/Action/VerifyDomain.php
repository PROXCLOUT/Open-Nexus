<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Dns\DomainVerifier;
use App\Entity\Domain;
use App\Entity\Job;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'domain.verify')]
final class VerifyDomain extends AbstractAction
{
    public function __construct(EntityManagerInterface $em, private readonly DomainVerifier $verifier)
    {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $domain = $this->em->find(Domain::class, $job->getPayload()['domainId']) ?? throw new JobFailure('domain.not_found');
        $this->verifier->check($domain, $job->getActor());
    }
}
