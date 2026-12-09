<?php

declare(strict_types=1);

namespace App\Node;

use App\Api\ProblemException;
use App\Entity\JoinToken;
use App\Entity\Node;
use App\Event\Events;
use App\Job\JobFailure;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Nexusd\Signer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The control plane's side of joining a server (ADR-0029, section 5): join file, first contact, technical check, admission, revocation.
 *
 * The control plane CALLS the worker (through the relay, never directly); trust grows in steps: the join file as the operator carries it, the channel-bound
 * join proof (candidate key set, no trust yet), the green baseline, and finally the human with the second signature (`node.admit` at the nexusd of the main
 * server, which alone writes the list the relay takes its targets and pins from). Nothing here can admit a node by itself.
 */
final class NodeJoin
{
    public const FILE_PREFIX = 'nxjoin1.';
    private const MIN_MINUTES = 5;
    private const MAX_MINUTES = 60;
    private const DEFAULT_MINUTES = 15;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NexusdClients $clients,
        private readonly RelayGateway $relay,
        private readonly Signer $signer,
        private readonly Nodes $nodes,
        private readonly PublicAddresses $addresses,
        private readonly Events $events,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Creates the node (status `joining`), the token and the join file. The file is returned once; only the check value of the token is stored.
     *
     * @param list<string> $roles
     *
     * @return array{token: JoinToken, node: Node, joinFile: string, fingerprint: string}
     *
     * @throws ProblemException 422 node.address_invalid|validation.failed, 409 node.address_taken
     * @throws NexusdException  the local nexusd or the relay is not available
     */
    public function create(string $name, string $addressInput, array $roles, ?int $minutes, string $createdBy): array
    {
        $minutes ??= self::DEFAULT_MINUTES;
        $minutes >= self::MIN_MINUTES && $minutes <= self::MAX_MINUTES || throw ProblemException::invalid('expiresInMinutes', self::MIN_MINUTES.' to '.self::MAX_MINUTES);
        $roles = array_values(array_unique($roles ?: Node::WORKER_ROLES));
        array_diff($roles, Node::WORKER_ROLES) === [] || throw ProblemException::invalid('roles', 'one of: '.implode(', ', Node::WORKER_ROLES));
        $this->em->getRepository(Node::class)->findOneBy(['name' => $name]) === null || throw ProblemException::invalid('name', 'taken');
        ['ip' => $ip, 'address' => $address] = WorkerAddress::parse($addressInput);
        foreach ($this->em->getRepository(Node::class)->findAll() as $other) {
            $other->getStatus() !== 'revoked' && $other->address() === $address && throw ProblemException::invalid('address', 'taken');
        }
        $panel = array_values(array_filter(array_values(array_diff_key($this->addresses->forLocal(), ['hostname' => 1]))));
        $panel !== [] || throw ProblemException::invalid('panelAddress', 'the public address of this server (NEXUS_PUBLIC_IPV4/6 or the address of the local node) is not set: the worker needs it for its firewall');
        in_array($ip, $panel, true) && throw new ProblemException(422, 'node.address_invalid');

        $relay = $this->relay->transportKeys();
        $keys = $this->signingKeys();
        KeySets::isEd25519Pem($keys[0]) || throw new NexusdException('nexusd.key_missing');
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = new \DateTimeImmutable('+'.$minutes.' minutes');

        $node = new Node($name, $roles, 'https://'.$address, false, null, 'joining');
        $joinToken = new JoinToken($name, $roles, JoinToken::hash($token), $expires, $createdBy);
        $joinToken->bind($node, $address);
        // the relay may call this address once the main server's nexusd has registered it (and only then): first contact is never an address from a request
        $this->clients->for($this->nodes->local())->call('node.join.expect', ['nodeId' => $node->getId(), 'address' => $address, 'ttlSeconds' => max(60, $minutes * 60)], 'join.expect:'.$node->getId());
        $this->em->persist($node);
        $this->em->persist($joinToken);
        $this->em->flush();

        $file = [
            'v' => 1, 'nodeId' => $node->getId(), 'name' => $name, 'roles' => $roles, 'address' => $address, 'token' => $token,
            'expiresAt' => $expires->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'controlPlaneKeys' => $keys, 'relayKeys' => $relay['keys'], 'panelAddresses' => $panel,
        ];

        return [
            'token' => $joinToken,
            'node' => $node,
            'joinFile' => self::FILE_PREFIX.rtrim(strtr(base64_encode(json_encode($file, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '='),
            'fingerprint' => KeySets::fingerprint($keys),
        ];
    }

    /**
     * The signing key set handed to a worker (HP-08, MN-40): Ed25519 and, with NEXUSD_PQ_KEY, ML-DSA-65. With the second key the worker's
     * nexusd requires X-Nexus-Signature-PQ on every request, which the relay forwards unchanged (MN-42).
     *
     * @return non-empty-list<string>
     */
    private function signingKeys(): array
    {
        $keys = [$this->signer->publicKey()];
        $pq = $this->signer->pqPublicKey();
        $pq === null || $keys[] = $pq;

        return $keys;
    }

    /** The fingerprint of the signing key set of this control plane: the operator compares it with the installer output on the new server */
    public function panelFingerprint(): string
    {
        try {
            return KeySets::fingerprint($this->signingKeys());
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * One step of the connection (job `node.connect` and every reconcile run): first contact if there is no candidate yet, then the technical check.
     * Safe to repeat. Returns the state in words for logs and tests: unreachable|waiting|proof_failed|pending_approval|baseline_red.
     */
    public function connect(Node $node): string
    {
        if ($node->isLocal() || $node->getStatus() !== 'joining') {
            return $node->getStatus();
        }
        if ($node->getFingerprint() === null) {
            $step = $this->firstContact($node);
            if ($step !== null) {
                return $step;
            }
        }

        return $this->check($node);
    }

    private function firstContact(Node $node): ?string
    {
        $token = $this->em->getRepository(JoinToken::class)->findOneBy(['nodeId' => $node->getId()]);
        if ($token === null || !$token->usable()) {
            return 'waiting'; // expired, revoked or used up: nothing to ask any more; the node stays `joining` and can be deleted
        }
        try {
            $answer = $this->relay->joinProof($node, $token->getTokenHash());
        } catch (NexusdException $e) {
            if ($e->errorCode !== 'node.join_proof_failed') {
                $this->logger->info('Join proof for {node}: {code}', ['node' => $node->getName(), 'code' => $e->errorCode]);

                return 'unreachable'; // port closed, relay down, address not registered: ask again next time (no attempt used)
            }
            $answer = ['proofValid' => false, 'keys' => [], 'fingerprint' => ''];
        }
        if (!$answer['proofValid']) {
            $left = $token->failedAttempt();
            $this->em->flush();
            $this->events->publish('node.join_proof_failed', ['node' => $node->getName(), 'attempt' => $token->getAttempts()], ['nodeId' => $node->getId()], 'node.join_proof_failed:'.$node->getId().':'.$token->getAttempts());
            $left || $this->logger->warning('Join proof for {node}: attempts used up', ['node' => $node->getName()]);

            return 'proof_failed';
        }
        // consume atomically: two runs at the same time must not both take the token
        $taken = $this->em->getConnection()->executeStatement('UPDATE join_tokens SET used_at = :now WHERE id = :id AND used_at IS NULL AND revoked_at IS NULL', ['now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $token->getId()]);
        if ($taken !== 1) {
            return 'waiting';
        }
        $this->em->refresh($token);
        $node->setCandidate($answer['keys'], $answer['fingerprint']); // a candidate, not trust: nothing is pinned before the human admits it
        $this->em->flush();

        return null;
    }

    private function check(Node $node): string
    {
        $client = $this->clients->for($node);
        try {
            $info = $client->call('node.info');
            if (($info['fingerprint'] ?? null) !== $node->getFingerprint()) {
                return $this->mismatch($node, (string) ($info['fingerprint'] ?? ''));
            }
            $baseline = $client->call('node.baseline');
        } catch (NexusdException $e) {
            $this->logger->info('Check of {node}: {code}', ['node' => $node->getName(), 'code' => $e->errorCode]);
            $e->errorCode === 'node.pin_mismatch' && $this->mismatch($node, '');

            return 'unreachable';
        }
        $node->recordPoll(array_intersect_key($info, array_flip(['nodeId', 'version', 'channel', 'backend', 'publicKey', 'fingerprint', 'apiLevel', 'cpuCount', 'memoryTotalMB', 'uptimeSeconds'])));
        $node->recordBaseline($baseline);
        $green = $node->baselineGreen();
        $green && $node->setStatus('pending_approval');
        $this->em->flush();

        return $green ? 'pending_approval' : 'baseline_red';
    }

    /** What answers on the address is not what proved itself: forget the candidate, alarm; the token is used, so a new join file is needed */
    private function mismatch(Node $node, string $found): string
    {
        $expected = (string) $node->getFingerprint();
        $this->events->publish('node.pin_mismatch', ['node' => $node->getName(), 'expected' => $expected, 'found' => $found], ['nodeId' => $node->getId()], 'node.pin_mismatch:'.$node->getId().':'.date('YmdH'));

        return 'proof_failed';
    }

    /**
     * Admission after the second signature: `node.admit` at the local nexusd (the list the relay reads), then `node.activate` at the worker.
     *
     * @param array<string, mixed>|null $approval the second signature, forwarded unchanged: nexusd verifies it itself
     *
     * @throws NexusdException|JobFailure
     */
    public function admit(Node $node, ?array $approval, string $requestId): void
    {
        $node->getStatus() === 'pending_approval' || $node->getStatus() === 'joining' && $node->getFingerprint() !== null || throw new JobFailure('node.not_pending');
        $fingerprint = (string) $node->getFingerprint();
        $local = $this->clients->for($this->nodes->local());
        $admitted = array_column($local->call('node.admitted.list')['nodes'] ?? [], null, 'nodeId')[$node->getId()] ?? null;
        if (!is_array($admitted) || ($admitted['fingerprint'] ?? null) !== $fingerprint) {
            $local->call('node.admit', ['nodeId' => $node->getId(), 'address' => (string) $node->address(), 'fingerprint' => $fingerprint, 'keys' => $node->getCandidateKeys()], $requestId.':admit', $approval);
        }
        $activation = $this->clients->for($node)->call('node.activate', [], $requestId.':activate');
        $node->recordBaseline(is_array($activation['baseline'] ?? null) ? $activation['baseline'] : ['ok' => true, 'checks' => []]);
        $node->setStatus('online');
        $this->em->flush();
        $this->events->publish('node.admitted', ['node' => $node->getName(), 'fingerprint' => $fingerprint], ['nodeId' => $node->getId()], 'node.admitted:'.$node->getId().':'.$fingerprint);
        $this->events->publish('node.joined', ['node' => $node->getName()], ['nodeId' => $node->getId()], 'node.joined:'.$node->getId());
    }

    /**
     * Re-admission after `opennexus node rekey` on the worker (ADR-0029, MN-31): the relay asks the ADMITTED address for the rekey proof (the old,
     * admitted identity signs the new key set, bound to the connection). A valid proof makes the new set a candidate, the node goes back to
     * `joining`, the technical check runs against the candidate and ends in `pending_approval`: the existing admission with the second signature
     * (`node.admit` replaces the entry) is the only way the new key gets trusted. Returns the state in words like connect().
     *
     * @throws NexusdException node.not_admitted|node.unreachable
     */
    public function rekey(Node $node): string
    {
        $node->isLocal() && throw new JobFailure('node.local');
        $node->getFingerprint() !== null && in_array($node->getStatus(), ['online', 'offline', 'draining', 'quarantined'], true) || throw new JobFailure('node.not_admitted');
        try {
            $answer = $this->relay->rekeyProof($node);
        } catch (NexusdException $e) {
            $e->errorCode === 'node.join_proof_failed' || throw $e;
            $answer = ['proofValid' => false, 'keys' => [], 'fingerprint' => ''];
        }
        if (!$answer['proofValid']) {
            // whoever answers at the address could not sign with the admitted identity: the same alarm as a foreign key (reinstall or attack)
            $this->mismatch($node, '');

            throw new JobFailure('node.join_proof_failed');
        }
        if ($answer['fingerprint'] === $node->getFingerprint()) {
            return $node->getStatus(); // nothing changed on the worker
        }
        $node->setCandidate($answer['keys'], $answer['fingerprint']);
        $node->setStatus('joining');
        $this->em->flush();
        $this->events->publish('node.rekeyed', ['node' => $node->getName(), 'fingerprint' => $answer['fingerprint']], ['nodeId' => $node->getId()], 'node.rekeyed:'.$node->getId().':'.$answer['fingerprint']);

        return $this->check($node);
    }

    /** Removes the node from the list of the relay (`node.revoke` at the local nexusd); idempotent */
    public function forget(Node $node, string $requestId): void
    {
        $node->isLocal() && throw new JobFailure('node.local');
        try {
            $this->clients->for($this->nodes->local())->call('node.revoke', ['nodeId' => $node->getId()], $requestId.':revoke');
        } catch (NexusdException $e) {
            $e->errorCode === 'node.not_admitted' || throw $e; // already gone from the list: the aim is reached
        }
    }

    /** Immediate revocation (no second signature, O-10): the entry and the firewall target go; every further operation at the node fails with `node.not_admitted` */
    public function revoke(Node $node, string $requestId): void
    {
        $this->forget($node, $requestId);
        $node->setStatus('revoked');
        $this->em->flush();
        $this->events->publish('node.revoked', ['node' => $node->getName()], ['nodeId' => $node->getId()], 'node.revoked:'.$node->getId());
    }
}
