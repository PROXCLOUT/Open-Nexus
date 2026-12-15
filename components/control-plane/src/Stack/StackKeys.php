<?php

declare(strict_types=1);

namespace App\Stack;

use App\Audit\Audit;
use App\Entity\Stack;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The deploy key of a stack (ADR-0030 section 2.1): created on the server, only the public half and the fingerprint come here. Also the state of the
 * server's approval (`approved-stacks`, section 2.4), which only a human with `sudo` on the server can change.
 */
final readonly class StackKeys
{
    /** The Ed25519 host key GitHub presents, pinned in nexusd (ADR-0030 2.2) */
    public const HOST_KEY = 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU';

    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Audit $audit)
    {
    }

    /** The key exists (idempotent); the first creation is audited. @return array{publicKey: string, fingerprint: string} */
    public function ensure(Stack $stack, string $actor): array
    {
        $r = $this->call($stack, 'stack.key.create');
        $isNew = $stack->getKeyFingerprint() !== (string) $r['fingerprint'];
        $stack->setKey((string) $r['publicKey'], (string) $r['fingerprint']);
        $this->em->flush();
        $isNew && $this->audit->record($actor, 'stack.key_created', $stack->getName(), ['stackId' => $stack->getId(), 'fingerprint' => (string) $r['fingerprint']]);

        return ['publicKey' => (string) $r['publicKey'], 'fingerprint' => (string) $r['fingerprint']];
    }

    /**
     * New key: the first call prepares it (the old one stays valid, the panel shows the new public key for GitHub), the second call after the
     * operator registered it and approved the new fingerprint on the server makes it the key (nexusd checks it with a probe fetch).
     *
     * @return array<string, mixed>
     */
    public function rotate(Stack $stack, string $actor): array
    {
        $r = $this->call($stack, 'stack.key.rotate');
        $config = $stack->getConfig();
        if (($r['pending'] ?? false) === true) {
            $config['pendingKey'] = ['publicKey' => (string) $r['publicKey'], 'fingerprint' => (string) $r['fingerprint']];
        } else {
            unset($config['pendingKey']);
            $stack->setKey((string) $r['publicKey'], (string) $r['fingerprint']);
        }
        $stack->setConfig($config);
        $this->em->flush();
        $this->audit->record($actor, ($r['pending'] ?? false) === true ? 'stack.key_rotation_started' : 'stack.key_rotated', $stack->getName(), ['stackId' => $stack->getId(), 'fingerprint' => (string) $r['fingerprint']]);

        return $r;
    }

    public function delete(Stack $stack, string $actor): void
    {
        try {
            $this->cells->client($stack->getEnvironment())->call('stack.key.delete', ['stackId' => $stack->stackId()]);
        } catch (NexusdException $e) {
            in_array($e->httpStatus, [404, 409], true) || throw $e;
        }
        $config = $stack->getConfig();
        unset($config['pendingKey']);
        $stack->setConfig($config);
        $stack->setKey(null, null);
        $this->em->flush();
        $this->audit->record($actor, 'stack.key_deleted', $stack->getName(), ['stackId' => $stack->getId()]);
    }

    /**
     * Is the stack approved on the server, and for exactly this repository, ref and key? `unknown` when the server cannot be asked.
     *
     * @return array{state: string, list: string|null, command: string, differs: list<string>}
     */
    public function approval(Stack $stack): array
    {
        $command = StackRefs::approveCommand($stack);
        try {
            $r = $this->cells->client($stack->getEnvironment())->call('stack.approvals.list', []);
        } catch (NexusdException) {
            return ['state' => 'unknown', 'list' => null, 'command' => $command, 'differs' => []];
        }
        $list = (string) ($r['state'] ?? 'ok');
        if ($list === 'insecure') {
            return ['state' => 'insecure', 'list' => $list, 'command' => $command, 'differs' => []];
        }
        foreach ($r['entries'] ?? [] as $entry) {
            if (is_array($entry) && ($entry['stackId'] ?? null) === $stack->stackId()) {
                $differs = array_keys(array_filter(['repo' => ($entry['repo'] ?? '') !== $stack->getRepo(), 'ref' => ($entry['ref'] ?? '') !== $stack->getRef(), 'key' => ($entry['key'] ?? '') !== $stack->getKeyFingerprint()]));

                return ['state' => $differs === [] ? 'approved' : 'mismatch', 'list' => $list, 'command' => $command, 'differs' => $differs];
            }
        }

        return ['state' => 'pending', 'list' => $list, 'command' => $command, 'differs' => []];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function call(Stack $stack, string $op, array $args = []): array
    {
        try {
            return $this->cells->client($stack->getEnvironment())->call($op, ['stackId' => $stack->stackId()] + $args);
        } catch (NexusdException $e) {
            throw StackErrors::problem($e, $stack);
        }
    }
}
