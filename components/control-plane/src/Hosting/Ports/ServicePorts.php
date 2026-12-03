<?php

declare(strict_types=1);

namespace App\Hosting\Ports;

use App\Api\ProblemException;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\ServicePort;
use App\Entity\Subscription;
use App\Hosting\DbAccess\ExternalDatabaseAccess;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\System\Settings;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Public TCP and UDP ports of a service (a Minecraft server on 25565, a custom protocol). The desired state is the table `service_ports`; nexusd
 * (`port.set`, `port.delete`) carries it out as one forward per port in the node's port table, and `PortReconciler` repairs drift.
 *
 * Who gets which port: the plan limit `maxPublicPorts` (default 0 = feature off) caps the number per subscription (and per project, when the
 * project has its own limit). A customer asks for a number inside the operator's range (setting `ports.public` `{portMin, portMax}`, default
 * 20000-29999) or leaves it out and gets the next free one. An operator may ask for any number from 1024 on that is not reserved (25565 for
 * Minecraft); nexusd refuses the reserved ones again (the last word is its).
 */
final readonly class ServicePorts
{
    public const DEFAULT_RANGE = [20000, 29999];
    public const PROTOCOLS = ['tcp', 'udp'];
    /** A busy range: how many numbers are tried when nexusd names one of them as taken */
    private const AUTO_TRIES = 10;

    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private Settings $settings,
        private ExternalDatabaseAccess $databases,
    ) {
    }

    /**
     * Host ports no service port may take: system ports, nexusd and the dev stack (7700-7799), tunnel origins (18000-18999), cloudflared metrics,
     * the dev UI, the default SSH gateway port and the database forwards. The same list as nexusd (`reservedPublicPort`).
     */
    public static function reserved(int $port): bool
    {
        return $port < 1024 || ($port >= 7700 && $port <= 7799) || ($port >= 18000 && $port <= 18999) || in_array($port, [20241, 5173, 2222, 3306, 5432], true);
    }

    /**
     * Ports inside a project cell that belong to the platform: the cell's sshd (22), its website server (80, 443), the database engines and
     * the cache (3306, 5432, 6379), the session port of the database admin tool (19000-19999, TCP) and the candidate ports of a deploy
     * (40000-59999, TCP). Publishing one raw would bypass the edge (TLS, WAF) or open an internal tool. The same list as nexusd
     * (`ops.TargetPortForbidden`, which has the last word); UDP 19132 (Minecraft Bedrock) stays possible.
     */
    public static function targetForbidden(string $protocol, int $port): bool
    {
        return in_array($port, [22, 80, 443, 3306, 5432, 6379], true) || ($protocol === 'tcp' && (($port >= 19000 && $port <= 19999) || ($port >= 40000 && $port <= 59999)));
    }

    /**
     * The range customers draw from (setting `ports.public`, default 20000-29999). A damaged setting falls back to the default, and so does
     * a range that overlaps the one of the external databases (setting `database.external`): the two allocators must never hand out the same number.
     *
     * @return array{int, int}
     */
    public function range(): array
    {
        $stored = $this->settings->getJson('ports.public') ?? [];
        $min = $stored['portMin'] ?? self::DEFAULT_RANGE[0];
        $max = $stored['portMax'] ?? self::DEFAULT_RANGE[1];
        if (!is_int($min) || !is_int($max) || $min < 1024 || $max > 65535 || $min > $max) {
            return self::DEFAULT_RANGE;
        }
        [$dbMin, $dbMax] = $this->databases->range();
        if ($min <= $dbMax && $max >= $dbMin) {
            return self::DEFAULT_RANGE;
        }

        return [$min, $max];
    }

    /** The name customers connect to: the public host name of the node, else its public IPv4 address; null when the operator set none. */
    public function host(Node $node): ?string
    {
        return $node->getPublicHostname() ?? $node->getPublicIPv4();
    }

    /** @return list<ServicePort> */
    public function ofService(Service $service): array
    {
        /** @var list<ServicePort> $ports */
        $ports = $this->em->getRepository(ServicePort::class)->findBy(['service' => $service], ['protocol' => 'ASC', 'publicPort' => 'ASC']);

        return $ports;
    }

    /** Ports of a subscription or project (the limit `maxPublicPorts` counts them). */
    public function count(Subscription|Project $scope): int
    {
        $qb = $this->em->createQueryBuilder()->select('COUNT(p.id)')->from(ServicePort::class, 'p')->join('p.service', 's')->join('s.environment', 'e')->join('e.project', 'pr');
        $scope instanceof Project ? $qb->where('pr = :s') : $qb->where('pr.subscription = :s');

        return (int) $qb->setParameter('s', $scope)->getQuery()->getSingleScalarResult();
    }

    /** @throws ProblemException 409 limit.exceeded (also while the feature is off: the limit is 0) */
    public function assertRoom(Service $service): void
    {
        $project = $service->getEnvironment()->getProject();
        foreach ([[$project->getSubscription(), $project->getSubscription()->effectiveLimits()['maxPublicPorts'] ?? 0], [$project, $project->effectiveLimits()['maxPublicPorts'] ?? 0]] as [$scope, $max]) {
            if ($this->count($scope) + 1 > $max) {
                throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxPublicPorts', 'max' => (int) $max]);
            }
        }
    }

    /**
     * Publishes a port of the service.
     *
     * @param int|null $publicPort null: the next free port of the range
     * @param bool     $operator   may ask for numbers outside the range
     *
     * @throws ProblemException 422 port.service_invalid|port.out_of_range|port.reserved|port.target_forbidden, 409 port.in_use|port.exists|port.exhausted|limit.exceeded
     * @throws NexusdException  the node could not carry it out (nothing is stored then)
     */
    public function add(Service $service, string $protocol, int $targetPort, ?int $publicPort, ?string $name, bool $operator): ServicePort
    {
        $service->isDatabase() && throw new ProblemException(422, 'port.service_invalid'); // databases have their own, restricted external access (ADR-0024)
        in_array($protocol, self::PROTOCOLS, true) || throw ProblemException::invalid('protocol', 'tcp or udp');
        ($targetPort >= 1 && $targetPort <= 65535) || throw ProblemException::invalid('targetPort', '1 to 65535');
        // the platform's own listeners in the cell, and the web port the edge serves with TLS and WAF, are never published raw
        (self::targetForbidden($protocol, $targetPort) || $service->routePort() === $targetPort) && throw new ProblemException(422, 'port.target_forbidden');
        $node = $service->getEnvironment()->getProject()->getNode();
        $repository = $this->em->getRepository(ServicePort::class);
        $repository->findOneBy(['service' => $service, 'protocol' => $protocol, 'targetPort' => $targetPort]) === null || throw ProblemException::conflict('port.exists');
        $this->assertRoom($service);

        if ($publicPort !== null) {
            ($publicPort >= 1 && $publicPort <= 65535) || throw ProblemException::invalid('publicPort', '1 to 65535');
            self::reserved($publicPort) && throw new ProblemException(422, 'port.reserved');
            [$min, $max] = $this->range();
            $operator || ($publicPort >= $min && $publicPort <= $max) || throw new ProblemException(422, 'port.out_of_range', ['min' => $min, 'max' => $max]);
            $this->taken($node, $protocol, $publicPort) && throw ProblemException::conflict('port.in_use');
        }

        $skip = [];
        for ($try = 0; $try < ($publicPort === null ? self::AUTO_TRIES : 1); ++$try) {
            $number = $publicPort ?? $this->nextFree($node, $protocol, $skip);
            $port = $this->reserve($service, $protocol, $number, $targetPort, $name);
            try {
                $this->cells->call($service, 'port.set', ['proto' => $protocol, 'publicPort' => $number, 'targetPort' => $targetPort]);

                return $port;
            } catch (NexusdException $e) {
                $this->em->remove($port);
                $this->em->flush();
                if ($e->errorCode === 'port.in_use' || ($e->errorCode === 'ports.forbidden' && $publicPort === null)) {
                    // another node-level holder (not in this table), or a number the node reserves from its own configuration (approval
                    // page, SSH gateway, ...): a customer's own choice is final, a drawn one is skipped
                    $skip[$number] = true;
                    $publicPort === null || throw ($e->errorCode === 'port.in_use' ? ProblemException::conflict('port.in_use') : new ProblemException(422, 'port.reserved'));

                    continue;
                }
                throw match ($e->errorCode) {
                    'ports.forbidden' => new ProblemException(422, 'port.reserved'),
                    'port.target_forbidden' => new ProblemException(422, 'port.target_forbidden'),
                    default => $e,
                };
            }
        }

        throw ProblemException::conflict('port.exhausted');
    }

    /**
     * Stores the row under a lock on the subscription, so the limit `maxPublicPorts` cannot be exceeded by parallel requests (count and insert
     * are one step: PostgreSQL serialises on the locked row, SQLite serialises its writers anyway). The count is repeated after the flush as
     * the last guard: a row that slipped in nevertheless is rolled back and answered `409 limit.exceeded`.
     *
     * @throws ProblemException 409 limit.exceeded
     */
    private function reserve(Service $service, string $protocol, int $number, int $targetPort, ?string $name): ServicePort
    {
        $project = $service->getEnvironment()->getProject();

        // no wrapInTransaction: it would close the entity manager on a refusal, and a refusal here is an ordinary answer
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $port = null;
        try {
            $this->em->lock($project->getSubscription(), LockMode::PESSIMISTIC_WRITE);
            $this->assertRoom($service); // counted inside the lock
            $port = new ServicePort($service, $protocol, $number, $targetPort, $name);
            $this->em->persist($port);
            $this->em->flush();
            foreach ([$project->getSubscription(), $project] as $scope) {
                $max = (int) ($scope->effectiveLimits()['maxPublicPorts'] ?? 0);
                $this->count($scope) <= $max || throw ProblemException::conflict('limit.exceeded', ['limit' => 'maxPublicPorts', 'max' => $max]);
            }
            $connection->commit();

            return $port;
        } catch (\Throwable $e) {
            $connection->rollBack();
            $port === null || $this->em->detach($port);

            throw $e;
        }
    }

    /**
     * The ports a store template declares (`ports[]`), requested after its install with the rights of a customer: the preferred public port if it is
     * free and inside the range, else the next free one. Never fails the install: whatever cannot be had (limit reached, node unreachable) is reported
     * as skipped and the customer can add it by hand. Idempotent (an update runs it again).
     *
     * @param list<array<string, mixed>> $declared
     *
     * @return list<array{name: string, reason: string}> the ports that were not opened
     */
    public function requestAll(Service $service, array $declared): array
    {
        $skipped = [];
        foreach ($declared as $want) {
            $protocol = (string) $want['protocol'];
            $target = (int) $want['targetPort'];
            if ($this->em->getRepository(ServicePort::class)->findOneBy(['service' => $service, 'protocol' => $protocol, 'targetPort' => $target]) !== null) {
                continue;
            }
            try {
                try {
                    $this->add($service, $protocol, $target, isset($want['preferredPublicPort']) ? (int) $want['preferredPublicPort'] : null, (string) $want['name'], false);
                } catch (ProblemException $e) {
                    if (!isset($want['preferredPublicPort']) || !in_array($e->errorCode, ['port.in_use', 'port.out_of_range', 'port.reserved'], true)) {
                        throw $e;
                    }
                    $this->add($service, $protocol, $target, null, (string) $want['name'], false); // the wish did not fit: any free port will do
                }
            } catch (ProblemException|NexusdException $e) {
                $skipped[] = ['name' => (string) $want['name'], 'reason' => $e->errorCode];
            }
        }

        return $skipped;
    }

    /**
     * Closes and forgets a port. The node first (idempotent there): when it cannot be reached the row stays and the caller may try again.
     *
     * @throws NexusdException
     */
    public function remove(ServicePort $port): void
    {
        $this->close($port);
        $this->em->remove($port);
        $this->em->flush();
    }

    /**
     * Closes every port of a service that is about to be removed and schedules its rows for deletion (the caller flushes; SQLite does not enforce the
     * cascade of the foreign key, and a loaded row of a removed service would break the flush).
     *
     * @throws NexusdException
     */
    public function forget(Service $service): void
    {
        foreach ($this->ofService($service) as $port) {
            $this->close($port);
            $this->em->remove($port);
        }
    }

    /** No request id on purpose: nexusd keeps the result of an id, and a port may be opened and closed again under the same one. */
    private function close(ServicePort $port): void
    {
        $this->cells->idempotent($port->getService(), 'port.delete', ['proto' => $port->getProtocol(), 'publicPort' => $port->getPublicPort()]);
    }

    /**
     * The ports a node must publish: ports of services whose subscription is active and whose environment is usable. Anything else is closed:
     * the state of the subscription wins over the stored rows, like for the database forwards.
     *
     * @return list<ServicePort>
     */
    public function desired(Node $node): array
    {
        $wanted = [];
        /** @var list<ServicePort> $all */
        $all = $this->em->getRepository(ServicePort::class)->findAll();
        foreach ($all as $port) {
            $environment = $port->getService()->getEnvironment();
            if ($environment->getProject()->getNode()->getId() !== $node->getId() || !$environment->getSubscription()->isActive() || $environment->isPendingDeletion() || $environment->isQuarantined()) {
                continue;
            }
            $wanted[] = $port;
        }

        return $wanted;
    }

    /** Is the number used on this node: by a service port, an external database or the SSH gateway? */
    private function taken(Node $node, string $protocol, int $number): bool
    {
        return isset($this->used($node, $protocol)[$number]);
    }

    /** @return array<int, true> */
    private function used(Node $node, string $protocol): array
    {
        $used = [];
        /** @var list<ServicePort> $all */
        $all = $this->em->getRepository(ServicePort::class)->findBy(['protocol' => $protocol]);
        foreach ($all as $port) {
            $port->getService()->getEnvironment()->getProject()->getNode()->getId() === $node->getId() && $used[$port->getPublicPort()] = true;
        }
        if ($protocol === 'tcp') {
            foreach ($this->databases->forwards($node) as $forward) {
                $used[(int) $forward['hostPort']] = true;
            }
        }

        return $used;
    }

    /**
     * @param array<int, true> $skip numbers nexusd named as taken during this request
     *
     * @throws ProblemException 409 port.exhausted
     */
    private function nextFree(Node $node, string $protocol, array $skip): int
    {
        [$min, $max] = $this->range();
        $used = $this->used($node, $protocol) + $skip;
        for ($number = $min; $number <= $max; ++$number) {
            if (!isset($used[$number]) && !self::reserved($number)) {
                return $number;
            }
        }

        throw ProblemException::conflict('port.exhausted');
    }
}
