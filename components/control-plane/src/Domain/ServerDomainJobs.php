<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\Job;
use App\Entity\ServerDomain;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** `serverdomain.connect` (control, wildcard record, wildcard certificate), `serverdomain.disconnect`, `serverdomain.check`. */
final readonly class ServerDomainJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private ServerDomains $serverDomains, private TemporaryAddresses $addresses)
    {
    }

    public static function types(): array
    {
        return ['serverdomain.connect', 'serverdomain.disconnect', 'serverdomain.check'];
    }

    public function run(Job $job): ?array
    {
        $domain = $this->em->find(ServerDomain::class, $job->getPayload()['serverDomainId']);
        if ($domain === null) {
            if ($job->getType() === 'serverdomain.disconnect') {
                return null; // a repeated run after the commit
            }
            throw new JobFailure('serverdomain.not_found');
        }

        return match ($job->getType()) {
            'serverdomain.connect' => $this->serverDomains->connect($domain, $job),
            'serverdomain.check' => $this->check($domain),
            default => $this->disconnect($domain, $job),
        };
    }

    public function failed(Job $job): void
    {
        $domain = $this->em->find(ServerDomain::class, $job->getPayload()['serverDomainId'] ?? '');
        if ($domain !== null && $job->getType() === 'serverdomain.connect' && $domain->getStatus() !== 'ready') {
            $domain->setStatus('error');
            $domain->setLastErrorCode($job->getErrorCode());
            $this->em->flush();
        }
    }

    /** @return array<string, mixed> */
    private function check(ServerDomain $domain): array
    {
        $this->serverDomains->check($domain);

        return ['status' => $domain->getStatus(), 'record' => $domain->getRecord()['status'], 'certificate' => $domain->getCertificate()['status']];
    }

    private function disconnect(ServerDomain $domain, Job $job): ?array
    {
        $this->serverDomains->disconnect($domain, $job, $this->addresses);

        return null;
    }
}
