<?php

declare(strict_types=1);

namespace App\Download;

use App\Entity\Node;

/**
 * The seam to `GET /v1/exports/{id}` of nexusd (contracts/nexusd-ops.md, `cell.export`): the one data connection that is not a signed op. The transfer
 * token replaces the signature, between nodes the route goes through the relay (ADR-0029, phase 3; loopback for the local node). Tests replace it with a recording fake.
 */
interface ExportReader
{
    /**
     * @return \Generator<int, string> chunks of the archive
     *
     * @throws \App\Api\ProblemException 502 download.unavailable
     */
    public function read(Node $node, string $exportId, string $transferToken): \Generator;
}
