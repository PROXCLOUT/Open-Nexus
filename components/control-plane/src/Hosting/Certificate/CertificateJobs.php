<?php

declare(strict_types=1);

namespace App\Hosting\Certificate;

use App\Entity\Certificate;
use App\Entity\Domain;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CertificateJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells, private CertificateSync $sync)
    {
    }

    public static function types(): array
    {
        return ['certificate.issue', 'certificate.renew', 'certificate.delete'];
    }

    public function run(Job $job): ?array
    {
        $certificate = $this->em->find(Certificate::class, $job->getPayload()['certificateId']);
        if ($certificate === null) {
            if ($job->getType() === 'certificate.delete') {
                return null;
            }
            throw new JobFailure('certificate.not_found');
        }
        $environment = $certificate->getEnvironment() ?? throw new JobFailure('certificate.environment_missing');
        $environment->getStatus() === 'provisioning' && throw JobFailure::notReady();

        match ($job->getType()) {
            'certificate.issue' => $this->issue($certificate, $job),
            'certificate.renew' => $this->renew($certificate, $job),
            default => $this->delete($certificate, $job),
        };

        return null;
    }

    public function failed(Job $job): void
    {
        $certificate = $this->em->find(Certificate::class, $job->getPayload()['certificateId']);
        if ($certificate !== null && $job->getType() !== 'certificate.delete') {
            $certificate->setStatus('failed');
            $this->em->flush();
        }
    }

    /** The edge issues a certificate when it serves the host: set the route with the issuer and challenge, then read the status. */
    private function issue(Certificate $certificate, Job $job): void
    {
        $certificate->attempt();
        $domain = $this->em->getRepository(Domain::class)->findOneBy(['hostname' => ltrim($certificate->getHostname(), '*.')]);
        $service = $domain !== null && $domain->isVerified() ? $domain->getService() : null;
        if ($service !== null && $service->routePort() !== null) {
            $this->cells->call($service, 'edge.route.set', [
                'host' => $certificate->getHostname(), 'port' => $service->routePort(),
                'tls' => ['issuer' => $certificate->getIssuer(), 'challenge' => $certificate->getChallenge(), 'wildcard' => $certificate->isWildcard()],
            ], $job->step('route.set'));
        }
        $certificate->setStatus('pending');
        $this->em->flush();
        $this->sync->refresh($certificate);
    }

    private function renew(Certificate $certificate, Job $job): void
    {
        $certificate->isCustom() && throw new JobFailure('certificate.not_renewable');
        $certificate->attempt();
        $this->cells->client($certificate->getEnvironment())->call('edge.cert.renew', ['host' => $certificate->getHostname()], $job->step('renew'));
        $certificate->setStatus('renewing');
        $this->em->flush();
        $this->sync->refresh($certificate, true);
    }

    private function delete(Certificate $certificate, Job $job): void
    {
        $this->cells->client($certificate->getEnvironment())->call('edge.cert.delete', ['host' => $certificate->getHostname()], $job->step('delete'));
        $this->em->remove($certificate);
        $this->em->flush();
    }
}
