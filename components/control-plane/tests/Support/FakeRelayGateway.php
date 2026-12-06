<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Node;
use App\Nexusd\NexusdException;
use App\Node\KeySets;
use App\Node\RelayGateway;

/** The relay's first contact in tests: answers like a worker that holds the token of the join file (or does not). */
final class FakeRelayGateway implements RelayGateway
{
    /** @var list<string> SPKI PEM of the relay transport key */
    public array $transport = [];
    /** @var array<string, list<string>> node address (`<ip>:7701`) => key set the worker at that address proves */
    public array $workers = [];
    /** @var array<string, string> node address => check value the worker at that address was given (join file) */
    public array $checkValues = [];
    /** @var list<string> check values asked, in order */
    public array $asked = [];
    public bool $reachable = true;

    public static function key(): string
    {
        return openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]))['key'];
    }

    public function transportKeys(): array
    {
        $this->transport === [] && $this->transport = [self::key()];

        return ['keys' => $this->transport, 'fingerprint' => KeySets::fingerprint($this->transport)];
    }

    public function joinProof(Node $node, string $checkValue): array
    {
        $this->asked[] = $checkValue;
        $address = (string) $node->address();
        $this->reachable && isset($this->workers[$address]) || throw new NexusdException('node.unreachable', 502);
        $keys = $this->workers[$address];
        // the worker proves only with the check value of ITS join file: a server that does not have it cannot answer
        if (($this->checkValues[$address] ?? null) !== $checkValue) {
            return ['keys' => [], 'fingerprint' => '', 'proofValid' => false];
        }

        return ['keys' => $keys, 'fingerprint' => KeySets::fingerprint($keys), 'proofValid' => true];
    }
}
