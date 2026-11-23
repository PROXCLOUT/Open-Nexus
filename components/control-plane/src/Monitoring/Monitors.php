<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\Incident;
use App\Entity\Monitor;
use App\Entity\MonitorLocation;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\User;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Monitors: validation of the spec per type, the ownership rule for targets (an abuse guard: a customer can only check what is theirs),
 * managed monitors (one per routed domain, cannot be deleted), create, change, delete.
 */
final readonly class Monitors
{
    public const SCOPES = ['domain', 'service', 'environment', 'node', 'platform'];
    /** Keys that name the target: fixed for managed monitors */
    private const TARGET_KEYS = ['url', 'host', 'port', 'dnsRecordType', 'expectedValue'];
    private const HOST = '/^(?=.{1,253}$)([A-Za-z0-9_]([A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?)(\.[A-Za-z0-9_]([A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?)*$/';

    public function __construct(
        private EntityManagerInterface $em,
        private Access $access,
        private Locations $locations,
        private MonitoringSettings $settings,
        private Audit $audit,
    ) {
    }

    /** @throws ProblemException 404 */
    public function find(string $id): Monitor
    {
        return $this->access->load(Monitor::class, $id);
    }

    /** @return array<string, mixed> a new monitor from a `MonitorInput` */
    public function create(Body $body, User $user, ?\DateTimeImmutable $now = null): Monitor
    {
        $now ??= new \DateTimeImmutable();
        $type = (string) $body->string('type', 1, 16);
        in_array($type, Monitor::TYPES, true) || throw ProblemException::invalid('type', 'one of: '.implode(', ', Monitor::TYPES));
        $type === 'dns' && throw new ProblemException(422, 'monitor.type_unsupported', ['type' => $type]);
        $scope = $body->object('scope');
        $spec = $this->spec($type, $body->object('spec'));
        [$customerId, $subscriptionId, $environmentId, $projectId, $scopeType, $scopeId] = $this->owner($scope, $type, $spec);
        $subscriptionId === null || $this->assertRoom($subscriptionId);

        $monitor = new Monitor(
            $body->string('name', 1, 80),
            $type,
            $spec,
            $scopeType,
            $scopeId,
            $customerId,
            $subscriptionId,
            $environmentId,
            $projectId,
            $this->interval($body->optionalInt('intervalSeconds', 30, 3600)),
            $this->locationIds($body->optionalList('locations', 1, 20)),
            $body->optionalInt('failuresBeforeDown', 1, 10) ?? $this->settings->int('defaultFailuresBeforeDown'),
            false,
            $body->optionalBool('paused') ?? false,
        );
        $this->em->persist($monitor);
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'monitor.created', $monitor->getId(), ['name' => $monitor->getName(), 'type' => $type], $customerId, $subscriptionId, $projectId);

        return $monitor;
    }

    public function update(Monitor $monitor, Body $body, User $user, ?\DateTimeImmutable $now = null): Monitor
    {
        $now ??= new \DateTimeImmutable();
        if ($monitor->isManaged() && $body->has('name') && $body->string('name', 1, 80) !== $monitor->getName()) {
            throw ProblemException::invalid('name', 'managed monitors keep their name');
        }
        $spec = $monitor->getSpec();
        if ($body->has('spec')) {
            $merged = array_replace($spec, $body->object('spec'));
            $merged = $this->spec($monitor->getType(), $merged);
            if ($monitor->isManaged() && array_intersect_key($merged, array_flip(self::TARGET_KEYS)) !== array_intersect_key($spec, array_flip(self::TARGET_KEYS))) {
                throw ProblemException::invalid('spec', 'the target of a managed monitor cannot change');
            }
            if (!$monitor->isManaged() && array_intersect_key($merged, array_flip(self::TARGET_KEYS)) !== array_intersect_key($spec, array_flip(self::TARGET_KEYS))) {
                $this->assertTargetOwned($monitor->getScopeType(), $monitor->getScopeId(), $merged);
            }
            $spec = $merged;
        }
        $monitor->rename($body->optionalString('name', 1, 80) ?? $monitor->getName());
        $monitor->configure(
            $spec,
            $body->has('intervalSeconds') ? $this->interval($body->optionalInt('intervalSeconds', 30, 3600)) : $monitor->getIntervalSeconds(),
            $body->has('locations') ? $this->locationIds($body->optionalList('locations', 1, 20)) : $monitor->getLocations(),
            $body->optionalInt('failuresBeforeDown', 1, 10) ?? $monitor->getFailuresBeforeDown(),
        );
        $paused = $body->optionalBool('paused');
        if ($paused !== null && $paused !== $monitor->isPaused()) {
            $monitor->pause($paused, $now);
            $paused && $this->closeQuietly($monitor, $now); // pausing is no outage and no incident
        }
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'monitor.updated', $monitor->getId(), ['name' => $monitor->getName(), 'fields' => implode(',', array_keys($body->all()))], $monitor->customerId() ?: null, $monitor->subscriptionId(), $monitor->projectId() ?: null);

        return $monitor;
    }

    public function delete(Monitor $monitor, User $user, ?\DateTimeImmutable $now = null): void
    {
        $monitor->isManaged() && throw ProblemException::conflict('monitor.managed');
        $this->closeQuietly($monitor, $now ?? new \DateTimeImmutable());
        $this->purge($monitor);
        $this->audit->recordIds($user->getEmail(), 'monitor.deleted', $monitor->getId(), ['name' => $monitor->getName()], $monitor->customerId() ?: null, $monitor->subscriptionId(), $monitor->projectId() ?: null);
    }

    /**
     * One managed http monitor per routed, verified domain (when `autoMonitorDomains` is on); managed monitors of domains that are gone are removed.
     * Called from every `nexus:monitors:run`, so a domain gets its monitor within one cycle of being verified.
     *
     * @return int created monitors
     */
    public function ensureManaged(): int
    {
        $created = 0;
        $existing = [];
        foreach ($this->em->getRepository(Monitor::class)->findBy(['managed' => true, 'scopeType' => 'domain']) as $monitor) {
            $existing[$monitor->getScopeId()] = $monitor;
        }
        $domains = $this->settings->bool('autoMonitorDomains') ? $this->em->createQuery('SELECT d FROM '.Domain::class.' d WHERE d.verificationStatus = :v AND d.service IS NOT NULL')->setParameter('v', 'verified')->getResult() : [];
        $seen = [];
        /** @var Domain $domain */
        foreach ($domains as $domain) {
            $seen[$domain->getId()] = true;
            if (isset($existing[$domain->getId()]) || $domain->getEnvironment()->isPendingDeletion()) {
                continue;
            }
            $this->em->persist(new Monitor(
                $domain->getHostname(), 'http', ['url' => 'https://'.$domain->getHostname().'/', 'method' => 'GET', 'followRedirects' => true, 'expectedStatus' => [200, 204, 301, 302, 303, 307, 308], 'timeoutSeconds' => 10],
                'domain', $domain->getId(), $domain->customerId(), $domain->subscriptionId(), $domain->getEnvironment()->getId(), $domain->projectId(),
                300, [MonitorLocation::BUILTIN_ID, ...$this->locations->externalIds()], $this->settings->int('defaultFailuresBeforeDown'), true,
            ));
            ++$created;
        }
        foreach ($existing as $domainId => $monitor) {
            if (!isset($seen[$domainId])) {
                $this->closeQuietly($monitor, new \DateTimeImmutable());
                $this->purge($monitor);
            }
        }
        $this->em->flush();

        return $created;
    }

    /** Resolves an open incident without raising `monitor.up` (the monitor is paused or gone: not a recovery) */
    private function closeQuietly(Monitor $monitor, \DateTimeImmutable $now): void
    {
        foreach ($this->em->getRepository(Incident::class)->findBy(['sourceType' => 'monitor', 'sourceId' => $monitor->getId()]) as $incident) {
            $incident->isResolved() || $incident->resolve($now);
        }
        $this->em->flush();
    }

    private function purge(Monitor $monitor): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM monitor_results WHERE monitor_id = ?', [$monitor->getId()]);
        $this->em->remove($monitor);
        $this->em->flush();
    }

    private function assertRoom(string $subscriptionId): void
    {
        $count = (int) $this->em->createQuery('SELECT COUNT(m.id) FROM '.Monitor::class.' m WHERE m.subscriptionId = :s')->setParameter('s', $subscriptionId)->getSingleScalarResult();
        $count < $this->settings->int('maxMonitorsPerSubscription') || throw ProblemException::conflict('monitor.limit_reached', ['limit' => $this->settings->int('maxMonitorsPerSubscription')]);
    }

    private function interval(?int $requested): int
    {
        $min = $this->settings->int('minIntervalSeconds');
        $interval = $requested ?? max($min, 60);
        $interval >= $min || throw ProblemException::invalid('intervalSeconds', "at least {$min}");

        return $interval;
    }

    /**
     * @param list<mixed>|null $requested
     *
     * @return list<string>
     */
    private function locationIds(?array $requested): array
    {
        $enabled = array_filter($this->locations->all(), static fn (MonitorLocation $l) => $l->isEnabled());
        $known = array_map(static fn (MonitorLocation $l) => $l->getId(), $enabled);
        $ids = $requested === null ? [MonitorLocation::BUILTIN_ID, ...$this->locations->externalIds()] : array_values(array_unique($requested));
        foreach ($ids as $id) {
            is_string($id) && in_array($id, $known, true) || throw ProblemException::invalid('locations', 'unknown or disabled location');
        }
        $external = $this->locations->externalIds();
        if ($this->settings->bool('requireExternalLocation') && $external !== [] && array_intersect($ids, $external) === []) {
            throw new ProblemException(422, 'monitor.external_location_required');
        }

        return array_values($ids);
    }

    /**
     * Validates and normalizes the spec of a type; unknown keys are dropped, so nothing unvetted is ever stored or sent to an agent.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public function spec(string $type, array $raw): array
    {
        $body = Body::of($raw);
        $timeout = $body->optionalInt('timeoutSeconds', 1, 30) ?? 10;
        $spec = match ($type) {
            'http' => $this->httpSpec($body),
            'tcp' => ['host' => $this->host($body), 'port' => $body->int('port', 1, 65535)],
            'tls_expiry' => ['host' => $this->host($body), 'port' => $body->optionalInt('port', 1, 65535) ?? 443, 'tlsWarnDays' => $body->optionalInt('tlsWarnDays', 1, 90) ?? $this->settings->int('tlsWarnDays')],
            default => throw new ProblemException(422, 'monitor.type_unsupported', ['type' => $type]),
        };

        return $spec + ['timeoutSeconds' => $timeout];
    }

    /** @return array<string, mixed> */
    private function httpSpec(Body $body): array
    {
        $url = $body->string('url', 8, 2048);
        $parts = parse_url($url);
        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match(self::HOST, trim($parts['host'], '[]')) !== 1 && filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP) === false) {
            throw ProblemException::invalid('url', 'http or https URL without credentials');
        }
        $method = $body->optionalString('method', 1, 8) ?? 'GET';
        in_array($method, ['GET', 'HEAD'], true) || throw ProblemException::invalid('method', 'GET or HEAD');
        $statuses = $body->optionalList('expectedStatus', 1, 20) ?? [200];
        foreach ($statuses as $code) {
            is_int($code) && $code >= 100 && $code <= 599 || throw ProblemException::invalid('expectedStatus', 'status codes 100-599');
        }

        return [
            'url' => $url, 'method' => $method, 'followRedirects' => $body->optionalBool('followRedirects') ?? true,
            'expectedStatus' => array_values($statuses), 'expectedBody' => $body->optionalString('expectedBody', 1, 200),
        ];
    }

    private function host(Body $body): string
    {
        $host = $body->string('host', 1, 253);

        return preg_match(self::HOST, $host) === 1 || filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : throw ProblemException::invalid('host', 'host name or IP address');
    }

    /**
     * The owner of a new monitor and whether the target belongs to it.
     *
     * @param array<string, mixed> $scope  `{type, id}`
     * @param array<string, mixed> $spec
     *
     * @return array{?string, ?string, ?string, ?string, string, ?string} customerId, subscriptionId, environmentId, projectId, scope type, scope id
     */
    private function owner(array $scope, string $type, array $spec): array
    {
        $scopeType = (string) ($scope['type'] ?? '');
        in_array($scopeType, self::SCOPES, true) || throw ProblemException::invalid('scope.type', 'one of: '.implode(', ', self::SCOPES));
        $id = isset($scope['id']) && is_string($scope['id']) && $scope['id'] !== '' ? $scope['id'] : null;

        if ($scopeType === 'platform' || $scopeType === 'node') {
            $this->access->require(null, 'monitor.system.manage'); // operators may check the platform: nodes and platform cells
            if ($scopeType === 'node') {
                $id !== null || throw ProblemException::invalid('scope.id', 'required');
                $this->em->find(Node::class, $id) ?? throw ProblemException::notFound('node.not_found');
            }

            return [null, null, null, null, $scopeType, $scopeType === 'node' ? $id : null];
        }
        $id !== null || throw ProblemException::invalid('scope.id', 'required');
        $subject = match ($scopeType) {
            'domain' => $this->access->load(Domain::class, $id, 'monitor.manage'),
            'service' => $this->access->load(Service::class, $id, 'monitor.manage'),
            default => $this->access->load(Environment::class, $id, 'monitor.manage'),
        };
        $this->assertTargetOwned($scopeType, $id, $spec);
        $environment = $subject instanceof Environment ? $subject : $subject->getEnvironment();

        return [$subject->customerId(), $subject->subscriptionId(), $environment->getId(), $environment->projectId(), $scopeType, $id];
    }

    /**
     * Host of a verified domain of the environment (domain scope: exactly that domain), nothing else. This is what keeps the monitors from being
     * used as a scanner or a source of load against third parties.
     *
     * @param array<string, mixed> $spec
     *
     * @throws ProblemException 422 monitor.target_not_owned
     */
    private function assertTargetOwned(string $scopeType, ?string $scopeId, array $spec): void
    {
        if ($scopeType === 'platform' || $scopeType === 'node') {
            return;
        }
        $host = strtolower(isset($spec['url']) ? (string) parse_url((string) $spec['url'], PHP_URL_HOST) : (string) ($spec['host'] ?? ''));
        $domains = match ($scopeType) {
            'domain' => array_filter([$this->em->find(Domain::class, (string) $scopeId)]),
            'service' => $this->em->getRepository(Domain::class)->findBy(['environment' => $this->em->find(Service::class, (string) $scopeId)?->getEnvironment()]),
            default => $this->em->getRepository(Domain::class)->findBy(['environment' => $scopeId]),
        };
        foreach ($domains as $domain) {
            if ($domain->isVerified() && strtolower($domain->getHostname()) === $host) {
                return;
            }
        }

        throw new ProblemException(422, 'monitor.target_not_owned', ['host' => $host]);
    }

    /** @return array<string, mixed> `Monitor` */
    public function view(Monitor $monitor, Uptime $uptime, ?int $now = null): array
    {
        $now ??= time();
        $spec = $monitor->getSpec();

        return [
            'id' => $monitor->getId(),
            'name' => $monitor->getName(),
            'type' => $monitor->getType(),
            'spec' => $spec,
            'scope' => ['type' => $monitor->getScopeType(), 'id' => $monitor->getScopeId()],
            'subscriptionId' => $monitor->subscriptionId(),
            'environmentId' => $monitor->getEnvironmentId(),
            'managed' => $monitor->isManaged(),
            'status' => $monitor->getStatus(),
            'intervalSeconds' => $monitor->getIntervalSeconds(),
            'locations' => $monitor->getLocations(),
            'paused' => $monitor->isPaused(),
            'failuresBeforeDown' => $monitor->getFailuresBeforeDown(),
            'uptime24h' => $uptime->percent24h($monitor, $now),
            'lastCheckAt' => \App\Entity\Wire::iso($monitor->getLastCheckAt()),
            'lastChangeAt' => \App\Entity\Wire::iso($monitor->getLastChangeAt()),
            'summaryKey' => ['key' => 'monitor.summary.'.$monitor->getStatus(), 'params' => ['monitor' => $monitor->getName(), 'target' => Results::target($monitor)]],
        ];
    }
}
