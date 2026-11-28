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

    /** B-04: without a configured approval page of nexusd the challenge carries no link (the panel's own ceremony stays the fallback) */
    public function testNoApprovalLinkWithoutAPage(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
        $this->authenticator($owner);

        $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);

        self::assertArrayHasKey('approvalUrl', $challenge);
        self::assertNull($challenge['approvalUrl']);
    }

    /** B-04: the link to nexusd's own page carries exactly the values the page shows and hashes (in the fragment, never sent to a server) */
    public function testTheApprovalLinkCarriesWhatTheHumanSees(): void
    {
        $_ENV['NEXUSD_APPROVAL_URL'] = $_SERVER['NEXUSD_APPROVAL_URL'] = 'https://approve.example.test/';
        putenv('NEXUSD_APPROVAL_URL=https://approve.example.test/');
        try {
            static::ensureKernelShutdown();
            $this->setUp(); // a kernel that reads the setting
            $owner = $this->user('owner@example.test');
            $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
            $this->authenticator($owner);
            $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
        } finally {
            unset($_ENV['NEXUSD_APPROVAL_URL'], $_SERVER['NEXUSD_APPROVAL_URL']);
            putenv('NEXUSD_APPROVAL_URL');
        }

        $url = parse_url($challenge['approvalUrl']);
        self::assertSame('approve.example.test', $url['host']);
        self::assertSame('/approve', $url['path']);
        parse_str($url['fragment'], $fragment);
        self::assertNotSame('', $fragment['ticket'] ?? '', 'the access ticket travels in the fragment');
        unset($fragment['ticket']);
        self::assertSame(['op' => 'cell.purge', 'target' => $environment->cellId(), 'nonce' => $challenge['nonce'], 'notAfter' => $challenge['expiresAt']], $fragment);
        self::assertArrayNotHasKey('query', $url, 'nothing the server could log');
    }

    /** Batch with the approval page: ONE link that lists the cells (no `approval.batch_unsupported`), and the origin the panel accepts the hand-back from */
    public function testABatchChallengeCarriesTheApprovalPageLinkAndOrigin(): void
    {
        $_ENV['NEXUSD_APPROVAL_URL'] = $_SERVER['NEXUSD_APPROVAL_URL'] = 'https://approve.example.test:8443/';
        putenv('NEXUSD_APPROVAL_URL=https://approve.example.test:8443/');
        try {
            static::ensureKernelShutdown();
            $this->setUp();
            $owner = $this->user('owner@example.test');
            $customer = $this->customer('Node GmbH', $owner);
            $one = $this->environment($customer, 'one');
            $two = $this->environment($customer, 'two');
            $this->authenticator($owner);
            $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'targets' => [['type' => 'environment', 'id' => $one->getId()], ['type' => 'environment', 'id' => $two->getId()]]]);
            self::assertSame(200, $this->statusCode(), json_encode($challenge));
            $single = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $one->getId()]]);
        } finally {
            unset($_ENV['NEXUSD_APPROVAL_URL'], $_SERVER['NEXUSD_APPROVAL_URL']);
            putenv('NEXUSD_APPROVAL_URL');
        }

        $cells = [$one->cellId(), $two->cellId()];
        sort($cells, SORT_STRING);
        self::assertSame($cells, $challenge['targets']);
        self::assertSame('https://approve.example.test:8443', $challenge['approvalOrigin']);
        self::assertSame('https://approve.example.test:8443', $single['approvalOrigin']);
        $url = parse_url($challenge['approvalUrl']);
        self::assertSame('/approve', $url['path']);
        parse_str($url['fragment'], $fragment);
        unset($fragment['ticket']);
        self::assertSame(['op' => 'cell.purge', 'targets' => implode(',', $cells), 'nonce' => $challenge['nonce'], 'notAfter' => $challenge['expiresAt']], $fragment);
    }

    public function testNoApprovalOriginWithoutAPage(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
        $this->authenticator($owner);
        $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
        self::assertArrayHasKey('approvalOrigin', $challenge);
        self::assertNull($challenge['approvalOrigin']);
    }

    /** B-04: what the page of nexusd hands back is relayed unchanged; nexusd verifies it, the control plane only checks that it belongs to its own challenge */
    public function testTheEnvelopeOfTheNexusdPageIsRelayedUnchanged(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
        $this->authenticator($owner);
        $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
        $assertion = $this->authenticator($owner)->assertion($challenge['publicKey']['challenge']);
        $envelope = ['type' => 'webauthn', 'credentialId' => $assertion['id']] + $assertion['response'] + ['nonce' => $challenge['nonce'], 'notAfter' => $challenge['expiresAt']];
        unset($envelope['userHandle']);
        $approvals = static::getContainer()->get(Approvals::class);
        $user = $this->managed($owner);

        // another operation or target than the one the challenge was made for is refused
        foreach ([['snapshot.delete', $environment->cellId()], ['cell.purge', 'c-01h00000000000000000000099']] as [$op, $target]) {
            try {
                $approvals->fromAssertion(['optionsId' => $challenge['optionsId'], 'envelope' => $envelope], $user, $op, $target);
                self::fail('a foreign operation or target must be refused');
            } catch (\App\Api\ProblemException $e) {
                self::assertSame('approval.invalid', $e->errorCode);
            }
        }
        // an incomplete envelope is refused
        foreach (['signature', 'clientDataJSON', 'credentialId'] as $missing) {
            try {
                $approvals->fromAssertion(['optionsId' => $challenge['optionsId'], 'envelope' => array_diff_key($envelope, [$missing => 1])], $user, 'cell.purge', $environment->cellId());
                self::fail("without {$missing}");
            } catch (\App\Api\ProblemException $e) {
                self::assertSame('approval.invalid', $e->errorCode);
            }
        }
        $out = $approvals->fromAssertion(['optionsId' => $challenge['optionsId'], 'envelope' => $envelope], $user, 'cell.purge', $environment->cellId());

        self::assertSame($envelope['signature'], $out['signature']);
        self::assertSame($envelope['clientDataJSON'], $out['clientDataJSON']);
        self::assertSame($envelope['credentialId'], $out['credentialId']);
        self::assertSame($challenge['expiresAt'], $out['notAfter']);
        self::assertSame($challenge['nonce'], $out['nonce']);
        // one challenge, one use
        try {
            $approvals->fromAssertion(['optionsId' => $challenge['optionsId'], 'envelope' => $envelope], $user, 'cell.purge', $environment->cellId());
            self::fail('the challenge is consumed');
        } catch (\App\Api\ProblemException $e) {
            self::assertSame('approval.invalid', $e->errorCode);
        }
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
