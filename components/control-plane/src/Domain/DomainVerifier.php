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
        $now ??= new \DateTimeImmutable();
        if (!$domain->isVerificationPending()) {
            return $domain->getVerificationStatus();
        }

        $domain->recordCheck($now);
        $token = $domain->getVerificationToken();
        if ($token !== null && in_array($token, array_map('trim', $this->dns->txt(Domain::CHALLENGE_PREFIX.$domain->getHostname())), true)) {
            $domain->markVerified();
            $this->em->flush();
            $this->events->publish('domain.verified', ['hostname' => $domain->getHostname()], $this->ids($domain));
            $domain->getService() === null || $this->jobs->enqueue('domain.route', $actor, $domain->getHostname(), ['domainId' => $domain->getId()], $domain->getSubscription(), ['type' => 'domain', 'id' => $domain->getId()]);

            return 'verified';
        }

        $started = $domain->getVerificationStartedAt() ?? $now;
        if ($started->modify('+'.self::MAX_AGE_DAYS.' days') <= $now) {
            $domain->failVerification();
            $this->events->publish('domain.verification_failed', ['hostname' => $domain->getHostname()], $this->ids($domain), 'domain.verification_failed:'.$domain->getId().':'.$started->getTimestamp());
        }
        $this->em->flush();

        return $domain->getVerificationStatus();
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
