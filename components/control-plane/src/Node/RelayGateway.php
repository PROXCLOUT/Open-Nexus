<?php

declare(strict_types=1);

namespace App\Node;

use App\Entity\Node;
use App\Nexusd\NexusdException;

/**
 * The two relay calls that are no nexusd operations (contracts/nexusd-ops.md "Relay als Node-Verbinder"): the transport key of the relay (for the
 * join file) and the first contact with a worker (join proof). Everything else goes through `NexusdClients` (`/v1/nodes/{nodeId}/ops`).
 */
interface RelayGateway
{
    /** @return array{keys: list<string>, fingerprint: string} SPKI PEMs of the relay transport key and the fingerprint of that key set @throws NexusdException */
    public function transportKeys(): array;

    /**
     * First contact: the relay connects to the address registered for the joining node (`node.join.expect`), asks for the join proof and checks it
     * against the check value of the token (the control plane keeps only `SHA-256("nxjoin-v1" || token)`, never the token; the HMAC key of the proof is
     * that very value). The answer is a foreign input and is validated strictly by the implementation.
     *
     * @param string $checkValue 64 hex characters
     *
     * @return array{keys: list<string>, fingerprint: string, proofValid: bool}
     *
     * @throws NexusdException node.unreachable|node.join_proof_failed|…
     */
    public function joinProof(Node $node, string $checkValue): array;
}
