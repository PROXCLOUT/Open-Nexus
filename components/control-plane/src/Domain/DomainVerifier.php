<?php

declare(strict_types=1);

namespace App\Domain;

use App\Entity\Domain;
use App\Event\Events;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;

/** Checks the TXT ownership proof; a verified domain with a service gets routed by a `domain.route` job. */
final readonly class DomainVerifier
{
    public const MAX_AGE_DAYS = 7;

    public function __construct(
        private EntityManagerInterface $em,
        private DnsResolver $dns,
        private JobQueue $jobs,
        private Events $events,
    ) {
    }

    /** @return string the resulting status: pending, verified or failed */
    public function check(Domain $domain, string $actor = 'system', ?\DateTimeImmutable $now = null): string
    {
        return $this->diagnose($domain, $actor, $now)['status'];
    }

    /**
     * Like `check`, plus why the proof is still missing (for the wizard): `txt_missing` (no TXT record at the name yet: not set or DNS not propagated),
     * `txt_mismatch` (a TXT record exists, but not ours: typo or an old value), `expired` (the proof window of 7 days ended); null once verified.
     *
     * @return array{status: string, reason: string|null}
     */
    public function diagnose(Domain $domain, string $actor = 'system', ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        if (!$domain->isVerificationPending()) {
            return ['status' => $domain->getVerificationStatus(), 'reason' => $domain->getVerificationStatus() === 'failed' ? 'expired' : null];
        }

        $domain->recordCheck($now);
        $token = $domain->getVerificationToken();
        $found = array_map('trim', $this->dns->txt(Domain::CHALLENGE_PREFIX.$domain->getHostname()));
        if ($token !== null && in_array($token, $found, true)) {
            $domain->markVerified();
            $this->em->flush();
            $this->events->publish('domain.verified', ['hostname' => $domain->getHostname()], $this->ids($domain));
            $domain->getService() === null && $domain->getStackId() === null || $this->jobs->enqueue('domain.route', $actor, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]);

            return ['status' => 'verified', 'reason' => null];
        }

        $started = $domain->getVerificationStartedAt() ?? $now;
        if ($started->modify('+'.self::MAX_AGE_DAYS.' days') <= $now) {
            $domain->failVerification();
            $this->events->publish('domain.verification_failed', ['hostname' => $domain->getHostname()], $this->ids($domain), 'domain.verification_failed:'.$domain->getId().':'.$started->getTimestamp());
        }
        $this->em->flush();
        $status = $domain->getVerificationStatus();

        return ['status' => $status, 'reason' => $status === 'failed' ? 'expired' : ($found === [] ? 'txt_missing' : 'txt_mismatch')];
    }

    /** Periodic run (nexus:reconcile) */
    public function checkPending(?\DateTimeImmutable $now = null): int
    {
        $pending = $this->em->getRepository(Domain::class)->findBy(['verificationStatus' => 'pending']);
        foreach ($pending as $domain) {
            $this->check($domain, 'system', $now);
        }

        return count($pending);
    }

    /** @return array<string, string> */
    private function ids(Domain $domain): array
    {
        return ['customerId' => $domain->customerId(), 'subscriptionId' => $domain->getSubscription()->getId(), 'domainId' => $domain->getId()];
    }
}
