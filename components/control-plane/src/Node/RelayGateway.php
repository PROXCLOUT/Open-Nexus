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

    /**
     * Re-admission after `opennexus node rekey` on the worker (ADR-0029, MN-31): the relay connects to the ADMITTED address, the worker answers with
     * its new key set and a signature of its OLD (admitted) identity over the TLS exporter of this connection and the new set. Valid = the new key
     * set becomes a candidate (node.info / node.baseline only) until the human admits it again with the second signature.
     *
     * @return array{keys: list<string>, fingerprint: string, proofValid: bool}
     *
     * @throws NexusdException node.not_admitted|node.unreachable|node.join_proof_failed|…
     */
    public function rekeyProof(Node $node): array;

    /**
     * Moves an export from one node to another through the relay (ADR-0029, MN-30): the relay reads `GET /v1/exports/{exportId}` at the source and
     * writes `PUT /v1/imports/{ticket}` at the target, streaming. A worker is named by its id (the relay takes address and key from its list), the
     * local node by its socket.
     *
     * @param array{exportId: string, transferToken: string, sha256: string, sizeBytes: int} $export result of `cell.export` at the source
     *
     * @throws NexusdException node.not_admitted|node.unreachable|transfer.integrity|…
     */
    public function transfer(Node $source, Node $target, array $export, string $ticket): void;
}
