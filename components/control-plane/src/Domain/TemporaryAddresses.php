<?php

declare(strict_types=1);

namespace App\Domain;

use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\Stack;
use App\Entity\ServerDomain;
use App\Entity\User;
use App\Event\Events;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Project\Projects;
use App\Nexusd\NexusdException;
use App\Security\Access;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Temporary addresses (ADR-0019): `<name>.<server domain>` for a service, no ownership proof (the wildcard is verified once), no certificate of
 * their own (the wildcard certificate of the server domain covers them). Optional expiry; an expired address loses its route.
 */
final readonly class TemporaryAddresses
{
    /** The reminder goes out this long before the end */
    public const WARN_BEFORE = '24 hours';
    public const MAX_DAYS = 365;

    public function __construct(
        private EntityManagerInterface $em,
        private ServerDomains $serverDomains,
        private Hostnames $hostnames,
        private DomainRenamer $renamer,
        private DomainRouter $router,
        private Cells $cells,
        private Usage $usage,
        private Events $events,
        private JobQueue $jobs,
        private Access $access,
    ) {
    }

    /**
     * The server domains the caller may issue an address on for this service: ready ones on the node that hosts the environment;
     * customers only those the operator released (`customerSelectable`).
     *
     * @return list<ServerDomain>
     */
    public function selectable(Service $service, bool $operator): array
    {
        $node = $service->getEnvironment()->getProject()->getNode();

        return array_values(array_filter($this->serverDomains->ofNode($node), static fn (ServerDomain $d) => $d->isReady() && ($operator || $d->isCustomerSelectable())));
    }

    /**
     * @throws ProblemException 422 serverdomain.not_available|validation.failed|domain.reserved, 409 domain.exists|limit.exceeded|serverdomain.not_ready
     */
    public function issue(Service $service, ?string $serverDomainId, ?string $label, ?\DateTimeImmutable $expiresAt, User $actor): Domain
    {
        $service->isDatabase() && throw new ProblemException(422, 'domain.service_invalid');
        $operator = $this->access->can('node.manage');
        $available = $this->selectable($service, $operator);
        if ($serverDomainId === null) {
            $serverDomain = $this->serverDomains->defaultFor($service->getEnvironment()->getProject()->getNode());
            $ids = array_map(static fn (ServerDomain $d) => $d->getId(), $available);
            $serverDomain = $serverDomain !== null && in_array($serverDomain->getId(), $ids, true) ? $serverDomain : ($available[0] ?? null);
        } else {
            $serverDomain = $this->em->find(ServerDomain::class, $serverDomainId);
            $serverDomain !== null && $serverDomain->getNode()->getId() === $service->getEnvironment()->getProject()->getNode()->getId() && ($operator || $serverDomain->isCustomerSelectable()) || throw new ProblemException(422, 'serverdomain.not_available');
        }
        $serverDomain ?? throw new ProblemException(422, 'serverdomain.not_available');
        $serverDomain->isReady() || throw ProblemException::conflict('serverdomain.not_ready');
        $this->assertExpiry($expiresAt);
        $this->usage->assertRoom($service->getEnvironment(), 'maxTemporaryAddresses');

        $label = $label === null ? $this->freeLabel($serverDomain) : $this->customLabel($label, $serverDomain);
        $domain = new Domain($service->getEnvironment(), $label.'.'.$serverDomain->getHostname(), $service, true);
        $domain->makeTemporary($serverDomain, $expiresAt);
        $this->em->persist($domain);
        $this->em->flush();
        $this->events->publish('domain.temporary_issued', ['hostname' => $domain->getHostname()], $this->ids($domain));
        $this->jobs->enqueue('domain.route', $actor, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]);

        return $domain;
    }

    /**
     * A temporary address for a stack of the operator (ADR-0030): the same rules as for a service, the route goes to the stack's one routed service.
     * Operators only (stacks are operator-only), so the limit of customer addresses does not apply.
     *
     * @throws ProblemException 422 serverdomain.not_available|validation.failed|domain.reserved, 409 domain.exists|serverdomain.not_ready
     */
    public function issueForStack(Stack $stack, ?string $serverDomainId, ?string $label, ?\DateTimeImmutable $expiresAt, User $actor): Domain
    {
        $environment = $stack->getEnvironment();
        $node = $environment->getProject()->getNode();
        $ready = array_values(array_filter($this->serverDomains->ofNode($node), static fn (ServerDomain $d) => $d->isReady()));
        if ($serverDomainId === null) {
            $serverDomain = $this->serverDomains->defaultFor($node);
            $serverDomain = $serverDomain !== null && $serverDomain->isReady() ? $serverDomain : ($ready[0] ?? null);
        } else {
            $serverDomain = $this->em->find(ServerDomain::class, $serverDomainId);
            $serverDomain !== null && $serverDomain->getNode()->getId() === $node->getId() || throw new ProblemException(422, 'serverdomain.not_available');
        }
        $serverDomain ?? throw new ProblemException(422, 'serverdomain.not_available');
        $serverDomain->isReady() || throw ProblemException::conflict('serverdomain.not_ready');
        $this->assertExpiry($expiresAt);

        $label = $label === null ? $this->freeLabel($serverDomain) : $this->customLabel($label, $serverDomain);
        $domain = new Domain($environment, $label.'.'.$serverDomain->getHostname(), null, true);
        $domain->routeToStack($stack->getId());
        $domain->makeTemporary($serverDomain, $expiresAt);
        $this->em->persist($domain);
        $this->em->flush();
        $this->events->publish('domain.temporary_issued', ['hostname' => $domain->getHostname()], ['customerId' => $domain->customerId(), 'subscriptionId' => $domain->getSubscription()->getId(), 'domainId' => $domain->getId()]);
        $this->jobs->enqueue('domain.route', $actor, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]);

        return $domain;
    }

    /** The address a new service gets by itself (not counted against the limit); without a ready server domain the old platform address. */
    public function automatic(Service $service): Domain
    {
        $environment = $service->getEnvironment();
        $serverDomain = $this->serverDomains->defaultFor($environment->getProject()->getNode());
        if ($serverDomain === null) {
            return new Domain($environment, $this->hostnames->platformAddress($service), $service, true);
        }
        $domain = new Domain($environment, $this->automaticLabel($service, $serverDomain).'.'.$serverDomain->getHostname(), $service, true);
        $domain->makeTemporary($serverDomain, null, true);

        return $domain;
    }

    /**
     * Makes the temporary domain the default address (ADR-0019): every web service (not a database) on the node that has no domain besides
     * platform addresses (no own domain, not even an unverified one, and no temporary address yet) gets one automatic address on the
     * default ready server domain. Automatic addresses are operator-issued, they do not count against `maxTemporaryAddresses` and ignore
     * `customerSelectable` (that only restricts what customers pick themselves). Idempotent; called when a server domain becomes ready or
     * default and by the reconcile run.
     *
     * @return int addresses issued
     */
    public function backfill(Node $node): int
    {
        $serverDomain = $this->serverDomains->defaultFor($node);
        if ($serverDomain === null) {
            return 0;
        }
        /** @var list<Service> $services */
        $services = $this->em->createQuery('SELECT s FROM '.Service::class.' s JOIN s.environment e JOIN e.project p WHERE p.node = :node AND s.kind <> :database')
            ->setParameter('node', $node)->setParameter('database', 'database')->getResult();
        $issued = 0;
        foreach ($services as $service) {
            foreach ($this->em->getRepository(Domain::class)->findBy(['service' => $service]) as $existing) {
                if ($existing->isTemporary() || !$existing->isPlatform()) {
                    continue 2;
                }
            }
            $domain = new Domain($service->getEnvironment(), $this->automaticLabel($service, $serverDomain).'.'.$serverDomain->getHostname(), $service, true);
            $domain->makeTemporary($serverDomain, null, true);
            $this->em->persist($domain);
            $this->em->flush();
            $this->events->publish('domain.temporary_issued', ['hostname' => $domain->getHostname()], $this->ids($domain));
            $this->jobs->enqueue('domain.route', JobQueue::SYSTEM, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]);
            ++$issued;
        }

        return $issued;
    }

    /**
     * Repair (nexus:reconcile): the program of a store stack that has a port of its own (e.g. the Lodestone core API next to its dashboard
     * website) gets its automatic address. Installs before 0.1.20 gave only the stack website one, so the program had no route at all.
     * Only programs without any domain are touched. Idempotent.
     *
     * @return int addresses issued
     */
    public function backfillStackPrograms(): int
    {
        /** @var list<Service> $services */
        $services = $this->em->createQuery('SELECT s FROM '.Service::class.' s WHERE s.kind IN (:kinds) AND s.stackParentId IS NULL')
            ->setParameter('kinds', ['app', 'catalog'])->getResult();
        $issued = 0;
        foreach ($services as $service) {
            if (!is_string($service->getSpec()['stack']['websiteId'] ?? null) || $service->routePort() === null || in_array($service->getStatus(), ['deleting', 'deleted'], true)
                || $this->em->getRepository(Domain::class)->findOneBy(['service' => $service]) !== null) {
                continue;
            }
            $domain = $this->automatic($service);
            $this->em->persist($domain);
            $this->em->flush();
            $domain->isTemporary() && $this->events->publish('domain.temporary_issued', ['hostname' => $domain->getHostname()], $this->ids($domain));
            $this->jobs->enqueue('domain.route', JobQueue::SYSTEM, $domain->getHostname(), ['domainId' => $domain->getId()], $domain, ['type' => 'domain', 'id' => $domain->getId()]);
            ++$issued;
        }

        return $issued;
    }

    /** Changes or clears (`null`) the expiry. @throws ProblemException 409 domain.not_temporary, 422 validation.failed */
    public function extend(Domain $domain, ?\DateTimeImmutable $expiresAt): void
    {
        $domain->isTemporary() || throw ProblemException::conflict('domain.not_temporary');
        $this->assertExpiry($expiresAt);
        $domain->expireAt($expiresAt);
        $this->em->flush();
    }

    /** The route goes, the address is deleted. Idempotent. */
    public function remove(Domain $domain, Job $job): void
    {
        $domain->routeTo(null);
        $this->router->sync($domain, $job);
        $this->em->remove($domain);
        $this->em->flush();
    }

    /**
     * Periodic (nexus:reconcile): the reminder 24 h before the end and the end itself.
     *
     * @return int addresses ended
     */
    public function expire(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $ended = 0;
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            $end = $domain->getExpiresAt();
            if ($end === null || !$domain->isTemporary()) {
                continue;
            }
            if ($end > $now) {
                if ($domain->getExpiryNotifiedAt() === null && $end <= $now->modify('+'.self::WARN_BEFORE)) {
                    $domain->markExpiryNotified($now);
                    $this->events->publish('domain.temporary_expiring', ['hostname' => $domain->getHostname(), 'expiresAt' => $end->format(\DATE_ATOM)], $this->ids($domain), 'domain.temporary_expiring:'.$domain->getId().':'.$end->getTimestamp());
                }
                continue;
            }
            try {
                $this->cells->idempotent($domain, 'route.delete', ['host' => $domain->getHostname()], 'expire:'.$domain->getId());
            } catch (NexusdException) {
                continue; // node unreachable: the next run tries again
            }
            $hostname = $domain->getHostname();
            $ids = $this->ids($domain);
            $this->em->remove($domain);
            $this->em->flush();
            $this->events->publish('domain.temporary_expired', ['hostname' => $hostname], $ids, 'domain.temporary_expired:'.$ids['domainId']);
            ++$ended;
        }
        $this->em->flush();

        return $ended;
    }

    private function assertExpiry(?\DateTimeImmutable $expiresAt): void
    {
        if ($expiresAt === null) {
            return;
        }
        $now = new \DateTimeImmutable();
        ($expiresAt <= $now || $expiresAt > $now->modify('+'.self::MAX_DAYS.' days')) && throw ProblemException::invalid('expiresAt', 'in the future, at most '.self::MAX_DAYS.' days');
    }

    /**
     * The label of an automatic address: ONE label `<service>-<project>` (`<service>-<environment>-<project>` outside production), so the
     * single wildcard certificate of the server domain covers it and no certificate of its own (Certificate Transparency, rate limits) is
     * needed. Taken, reserved, invalid or longer than 63 characters: shortened plus the last 6 characters of the service id.
     */
    public function automaticLabel(Service $service, ServerDomain $serverDomain): string
    {
        $environment = $service->getEnvironment();
        $parts = [$service->getName(), ...($environment->isProduction() ? [] : [Projects::slugify($environment->getName(), 20)]), $environment->getProject()->getSlug()];
        $label = mb_strtolower(implode('-', $parts));
        $free = fn (string $l) => preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $l) === 1 && !str_starts_with($l, 'xn--') && !NameGenerator::isReserved($l) && $this->isFree($l.'.'.$serverDomain->getHostname());
        if ($free($label)) {
            return $label;
        }
        $suffix = '-'.strtolower(substr($service->getId(), -6));
        $short = rtrim(substr($label, 0, 63 - strlen($suffix)), '-').$suffix;
        if ($free($short)) {
            return $short;
        }

        return $this->freeLabel($serverDomain);
    }

    private function freeLabel(ServerDomain $serverDomain): string
    {
        return NameGenerator::unique(fn (string $label) => $this->isFree($label.'.'.$serverDomain->getHostname()));
    }

    private function customLabel(string $label, ServerDomain $serverDomain): string
    {
        $label = mb_strtolower(trim($label));
        NameGenerator::isValid($label) || throw ProblemException::invalid('label', 'one label of 3 to '.NameGenerator::MAX_LENGTH.' letters, digits and hyphens, starting with a letter');
        NameGenerator::isReserved($label) && throw new ProblemException(422, 'domain.reserved');
        $this->isFree($label.'.'.$serverDomain->getHostname()) || throw ProblemException::conflict('domain.exists');

        return $label;
    }

    private function isFree(string $hostname): bool
    {
        if ($this->em->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]) !== null) {
            return false;
        }
        try {
            $this->renamer->assertFree($hostname);
        } catch (ProblemException) {
            return false; // still redirecting for a renamed domain
        }

        return true;
    }

    /** @return array<string, string> */
    private function ids(Domain $domain): array
    {
        return ['customerId' => $domain->customerId(), 'subscriptionId' => $domain->getSubscription()->getId(), 'serviceId' => (string) $domain->getService()?->getId(), 'domainId' => $domain->getId()];
    }
}
