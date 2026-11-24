<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Auth\Approvals;
use App\Entity\Node;
use App\Nexusd\NexusdException;
use App\Tests\ApiTestCase;

/** The challenge of the second signature binds the node (ADR-0017 no. 1, B-05): the same approval is useless on any other server. */
final class ApprovalChallengeTest extends ApiTestCase
{
    public function testTheChallengeNamesTheNodeThatHoldsTheTarget(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
        $this->authenticator($owner);

        $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
        $nodeId = $this->nexusd->call('node.info')['nodeId'];

        self::assertStringStartsWith('node_', $nodeId);
        self::assertSame(Approvals::digest('cell.purge', $nodeId, $environment->cellId(), $challenge['nonce'], $challenge['expiresAt']), $challenge['digest']);
        // the same data for another node gives another challenge: an approval cannot be moved to a second server
        self::assertNotSame(Approvals::digest('cell.purge', 'node_other', $environment->cellId(), $challenge['nonce'], $challenge['expiresAt']), $challenge['digest']);
        // and the format is exactly the one nexusd verifies
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', "cell.purge\n{$nodeId}\n{$environment->cellId()}\n{$challenge['nonce']}\n{$challenge['expiresAt']}", true)), '+/', '-_'), '='),
            $challenge['digest'],
        );
    }

    public function testTwoNodesGiveTwoChallenges(): void
    {
        $owner = $this->user('owner@example.test');
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, null, '10.77.0.2', 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $onLocal = $this->environment($this->customer('A GmbH', $owner), 'a');
        $onWorker = $this->environment($this->customer('B GmbH', $owner), 'b', node: $worker);
        $this->authenticator($owner);

        $a = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $onLocal->getId()]]);
        $b = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $onWorker->getId()]]);

        self::assertSame(Approvals::digest('cell.purge', $this->nexusd->call('node.info')['nodeId'], $onLocal->cellId(), $a['nonce'], $a['expiresAt']), $a['digest']);
        self::assertSame(Approvals::digest('cell.purge', $this->fleet->for($worker)->call('node.info')['nodeId'], $onWorker->cellId(), $b['nonce'], $b['expiresAt']), $b['digest']);
        self::assertNotSame($this->nexusd->call('node.info')['nodeId'], $this->fleet->for($worker)->call('node.info')['nodeId']);
    }

    public function testNoChallengeWhenTheNodeDoesNotSayWhoItIs(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
        $this->authenticator($owner);
        $this->nexusd->failures['node.info'] = new NexusdException('nexusd.unavailable');

        $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);

        $this->assertProblem(409, 'approval.node_unknown');
    }
}
