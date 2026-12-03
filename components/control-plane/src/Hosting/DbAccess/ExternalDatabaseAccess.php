<?php

declare(strict_types=1);

namespace App\Hosting\DbAccess;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Entity\Service;
use App\Entity\ServicePort;
use App\Entity\Subscription;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * External access to database services (ADR-0024).
 *
 * Default: a database is reachable from its own cell only. An operator may allow external access per subscription (access switch
 * `externalDatabase`, plan default or override); only then can a customer switch it on for ONE database service. That publishes a
 * port of the node (`node.ports.set`, role `db`) restricted to a MANDATORY source allowlist; TLS is mandatory in the engine.
 *
 * State per service lives in `spec.externalAccess`: `{enabled, port, sources[], since}`. The ports are always computed from this
 * state AND from the switch of the subscription (`forwards()`), so switching the subscription off closes its ports with the next
 * port list even before the closing job has finished.
 */
final readonly class ExternalDatabaseAccess
{
    public const MAX_SOURCES = 20;
    private const DEFAULT_RANGE = [33000, 33999];

    public function __construct(
        private EntityManagerInterface $em,
        private Settings $settings,
        #[Autowire('%env(NEXUS_BASE_DOMAIN)%')] private string $baseDomain,
    ) {
    }

    public function allowed(Subscription $subscription): bool
    {
        return ($subscription->effectiveAccess()['externalDatabase'] ?? false) === true;
    }

    public function anySourceAllowed(Subscription $subscription): bool
    {
        return $this->allowed($subscription) && ($subscription->effectiveAccess()['externalDatabaseAny'] ?? false) === true;
    }

    /** The name customers connect to (an operator points it at the node, like `ssh.<base domain>`). */
    public function host(): string
    {
        return 'db.'.$this->baseDomain;
    }

    /**
     * Port range for the public ports (setting `database.external` `{portMin, portMax}`, default 33000-33999).
     *
     * @return array{int, int}
     */
    public function range(): array
    {
        $stored = $this->settings->getJson('database.external') ?? [];
        $min = $stored['portMin'] ?? self::DEFAULT_RANGE[0];
        $max = $stored['portMax'] ?? self::DEFAULT_RANGE[1];
        if (!is_int($min) || !is_int($max) || $min < 1024 || $max > 65535 || $min > $max) {
            return self::DEFAULT_RANGE;
        }

        return [$min, $max];
    }

    /** @return array<string, mixed> `{enabled, port, sources, since}` (disabled: nothing is open) */
    public function stored(Service $service): array
    {
        $state = $service->getSpec()['externalAccess'] ?? [];

        return ['enabled' => ($state['enabled'] ?? false) === true, 'port' => $state['port'] ?? null, 'sources' => array_values($state['sources'] ?? []), 'since' => $state['since'] ?? null];
    }

    /** @return array<string, mixed> `DatabaseExternalAccess` of the API; never contains the password */
    public function view(Service $service): array
    {
        $subscription = $service->getEnvironment()->getSubscription();
        $state = $this->stored($service);
        $allowed = $this->allowed($subscription);
        $open = $allowed && $state['enabled'] && $state['port'] !== null;
        $connection = $service->getSpec()['connection'] ?? [];
        $postgres = ($service->getSpec()['engine'] ?? '') === 'postgres';

        return [
            'allowed' => $allowed,
            'allowAnySource' => $this->anySourceAllowed($subscription),
            'enabled' => $open,
            'host' => $open ? $this->host() : null,
            'port' => $open ? $state['port'] : null,
            'sources' => $open ? $state['sources'] : [],
            'maxSources' => self::MAX_SOURCES,
            'tls' => 'required',
            'connectionString' => $open ? $this->connectionString($postgres, (string) ($connection['username'] ?? ''), (string) ($connection['database'] ?? ''), (int) $state['port']) : null,
            'since' => $open ? $state['since'] : null,
        ];
    }

    /** Without the password (shown once at creation or rotation, never stored readable here). */
    private function connectionString(bool $postgres, string $user, string $database, int $port): string
    {
        $user = rawurlencode($user);
        $host = $this->host();

        return $postgres
            ? sprintf('postgresql://%s@%s:%d/%s?sslmode=require', $user, $host, $port, rawurlencode($database))
            : sprintf('mysql://%s@%s:%d/%s?ssl-mode=REQUIRED', $user, $host, $port, rawurlencode($database));
    }

    /**
     * Allowlist of an enable request: IPv4 addresses or CIDRs (the cell network has no IPv6), 1 to MAX_SOURCES entries,
     * no `/0` unless the operator allowed "any", no loopback/this-network/multicast/reserved ranges. Normalised (masked, unique, sorted).
     *
     * @param list<mixed> $raw
     *
     * @return list<string>
     */
    public function validateSources(array $raw, bool $any): array
    {
        ($raw !== [] && count($raw) <= self::MAX_SOURCES) || throw ProblemException::invalid('sources', 'between 1 and '.self::MAX_SOURCES.' IPv4 addresses or CIDRs');
        $out = [];
        foreach ($raw as $i => $entry) {
            $out[] = self::normalize($entry, $any, "sources.{$i}");
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    private static function normalize(mixed $entry, bool $any, string $field): string
    {
        is_string($entry) && preg_match('~^(\d{1,3}(?:\.\d{1,3}){3})(?:/(\d{1,2}))?$~', trim($entry), $m) === 1 || throw ProblemException::invalid($field, 'IPv4 address or CIDR (IPv6 is not supported)');
        $ip = ip2long($m[1]);
        $bits = isset($m[2]) ? (int) $m[2] : 32;
        ($ip !== false && $bits <= 32) || throw ProblemException::invalid($field, 'IPv4 address or CIDR');
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        $net = $ip & $mask;
        if ($bits === 0) {
            $any || throw ProblemException::invalid($field, 'every address (0.0.0.0/0) is not allowed for this subscription');

            return '0.0.0.0/0';
        }
        // loopback, "this network", link-local, multicast and reserved ranges can never be a customer
        $first = $net >> 24;
        ($first !== 0 && $first !== 127 && $first < 224 && ($net >> 16) !== 0xA9FE) || throw ProblemException::invalid($field, 'a public address range');

        return long2ip($net).'/'.$bits;
    }

    /** Host ports nexusd refuses for a `db` forward (same list as `ServicePorts::reserved`, without the database ports themselves). */
    private static function reservedHostPort(int $port): bool
    {
        return $port < 1024 || ($port >= 7700 && $port <= 7799) || ($port >= 18000 && $port <= 18999) || in_array($port, [20241, 5173], true);
    }

    /** Lowest free public port of the range (every database service of the platform has its own); skips the service ports of the node. */
    public function allocatePort(Service $service): int
    {
        $own = $this->stored($service)['port'];
        if (is_int($own)) {
            return $own;
        }
        [$min, $max] = $this->range();
        $used = [];
        foreach ($this->databases() as $database) {
            $port = $this->stored($database)['port'];
            is_int($port) && $used[$port] = true;
        }
        // the public service ports of the same node (TCP) share the host's port space: never hand out one of them (and ServicePorts skips ours)
        $node = $service->getEnvironment()->getProject()->getNode();
        /** @var list<ServicePort> $servicePorts */
        $servicePorts = $this->em->getRepository(ServicePort::class)->findBy(['protocol' => 'tcp']);
        foreach ($servicePorts as $servicePort) {
            $servicePort->getService()->getEnvironment()->getProject()->getNode()->getId() === $node->getId() && $used[$servicePort->getPublicPort()] = true;
        }
        for ($port = $min; $port <= $max; ++$port) {
            if (!isset($used[$port]) && !self::reservedHostPort($port)) {
                return $port;
            }
        }

        throw ProblemException::conflict('database.external_ports_exhausted');
    }

    /** @return list<Service> */
    public function databases(?Subscription $subscription = null): array
    {
        $all = $this->em->getRepository(Service::class)->findBy(['kind' => 'database']);

        return array_values(array_filter($all, static fn (Service $s) => $subscription === null || $s->getEnvironment()->getSubscription()->getId() === $subscription->getId()));
    }

    /**
     * The `db` forwards of a node: every database service whose external access is on AND whose subscription is allowed, active and
     * not suspended. Anything else is closed - the switch of the subscription wins over the stored state of the service.
     *
     * @return list<array<string, mixed>>
     */
    public function forwards(Node $node): array
    {
        $forwards = [];
        foreach ($this->databases() as $service) {
            $environment = $service->getEnvironment();
            $state = $this->stored($service);
            $subscription = $environment->getSubscription();
            if (!$state['enabled'] || !is_int($state['port']) || $state['sources'] === [] || !$this->allowed($subscription) || !$subscription->isActive()) {
                continue;
            }
            if ($environment->getProject()->getNode()->getId() !== $node->getId() || $environment->isPendingDeletion() || $environment->isQuarantined()) {
                continue;
            }
            $forwards[] = ['role' => 'db', 'proto' => 'tcp', 'hostPort' => $state['port'], 'cellPort' => (int) (($service->getSpec()['connection']['port'] ?? 3306)), 'cell' => $environment->cellId(), 'from' => $state['sources']];
        }

        return $forwards;
    }
}
