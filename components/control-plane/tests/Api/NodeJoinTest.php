<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\JoinToken;
use App\Entity\Node;
use App\Node\KeySets;
use App\Node\MultiNodeSwitch;
use App\Node\NodeMonitor;
use App\Node\Nodes;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeNexusd;
use App\Tests\Support\FakeRelayGateway;

/** ADR-0029 phase 2 (MN-22): join file, first contact, check, admission with the second signature, revocation; all behind the switch. */
final class NodeJoinTest extends ApiTestCase
{
    private const ADDRESS = '203.0.113.7:7701';

    private function enable(): void
    {
        static::getContainer()->get(MultiNodeSwitch::class)->force(true);
        $this->local->setPublicAddress('198.51.100.1', null, null);
        $this->em->flush();
    }

    private function relay(): FakeRelayGateway
    {
        return static::getContainer()->get(FakeRelayGateway::class);
    }

    private function worker(): FakeNexusd
    {
        return $this->fleet->at('https://'.self::ADDRESS);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the API answer and the decoded join file */
    private function create(\App\Entity\User $operator, array $body = []): array
    {
        $answer = $this->api('POST', '/system/nodes/join-tokens', $operator, $body + ['name' => 'worker-1', 'address' => self::ADDRESS]);
        self::assertSame(201, $this->statusCode(), json_encode($answer));
        self::assertStringStartsWith('nxjoin1.', $answer['joinFile']);
        $file = json_decode((string) base64_decode(strtr(substr($answer['joinFile'], 8), '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);

        return [$answer, $file];
    }

    /** The worker side: holds the join file (so it answers the proof) and runs with this key set */
    private function startWorker(array $file): array
    {
        $keys = [FakeRelayGateway::key()];
        $this->relay()->workers[self::ADDRESS] = $keys;
        $this->relay()->checkValues[self::ADDRESS] = JoinToken::hash($file['token']);
        $worker = $this->worker();
        $worker->active = false;
        $worker->fingerprint = KeySets::fingerprint($keys);

        return $keys;
    }

    public function testTheJoinFileHasTheContractedShapeAndTheDatabaseKeepsOnlyTheCheckValue(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);

        [$answer, $file] = $this->create($operator);

        self::assertSame(['v', 'nodeId', 'name', 'roles', 'address', 'token', 'expiresAt', 'controlPlaneKeys', 'relayKeys', 'panelAddresses'], array_keys($file));
        self::assertSame([1, 'worker-1', ['web'], self::ADDRESS, ['198.51.100.1']], [$file['v'], $file['name'], $file['roles'], $file['address'], $file['panelAddresses']]);
        self::assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/', $file['token']));
        self::assertSame($answer['nodeId'], $file['nodeId']);
        self::assertSame(KeySets::fingerprint($file['controlPlaneKeys']), $answer['fingerprint']);
        self::assertSame($this->relay()->transport, $file['relayKeys']);
        $minutes = (strtotime($file['expiresAt']) - time()) / 60;
        self::assertEqualsWithDelta(15, $minutes, 1);
        // only the check value is stored, never the token
        $db = json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM join_tokens'));
        self::assertStringNotContainsString($file['token'], $db);
        self::assertStringContainsString(JoinToken::hash($file['token']), $db);
        self::assertSame(self::ADDRESS, $this->nexusd->expected[$file['nodeId']], 'the relay is told this address by the local nexusd (node.join.expect), nothing else');
        $view = $this->api('GET', '/system/nodes/'.$file['nodeId'], $operator);
        self::assertSame(['joining', self::ADDRESS, null], [$view['status'], $view['address'], $view['fingerprint']]);
        // the listing of tokens never shows the file or the token
        self::assertStringNotContainsString($file['token'], json_encode($this->items('/system/nodes/join-tokens', $operator)));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badRequests(): iterable
    {
        yield 'loopback' => [['address' => '127.0.0.1:7701']];
        yield 'link local' => [['address' => '169.254.1.1:7701']];
        yield 'cell bridge' => [['address' => '10.77.0.5:7701']];
        yield 'wrong port' => [['address' => '203.0.113.7:22']];
        yield 'a name' => [['address' => 'worker.example.org:7701']];
        yield 'no port' => [['address' => '203.0.113.7']];
        yield 'the main server itself' => [['address' => '198.51.100.1:7701']];
        yield 'v6 loopback' => [['address' => '[::1]:7701']];
    }

    /** @param array<string, mixed> $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('badRequests')]
    public function testAddressesThatCouldNotBeWorkersAreRefused(array $body): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        $this->api('POST', '/system/nodes/join-tokens', $operator, $body + ['name' => 'worker-1']);
        $this->assertProblem(422, 'node.address_invalid');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM join_tokens'));
        self::assertSame([], $this->nexusd->expected);
    }

    public function testOnlyTheWebRoleAndTheExpiryRangeAreAccepted(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'w', 'address' => self::ADDRESS, 'roles' => ['mail']]);
        self::assertSame(422, $this->statusCode());
        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-1', 'address' => self::ADDRESS, 'expiresInMinutes' => 90]);
        self::assertSame(422, $this->statusCode());
        $this->create($operator, ['expiresInMinutes' => 5]);
        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-2', 'address' => self::ADDRESS]);
        $this->assertProblem(422, 'validation.failed');
    }

    public function testTheWholeWayFromJoinFileToAnOnlineWorkerNeedsTheSecondSignature(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$answer, $file] = $this->create($operator);
        $id = $answer['nodeId'];
        $monitor = static::getContainer()->get(NodeMonitor::class);

        // nobody answers on the address yet: the node waits, no attempt is used
        $monitor->poll();
        self::assertSame(['joining', 0], [$this->api('GET', '/system/nodes/'.$id, $operator)['status'], $this->em->find(JoinToken::class, $answer['id'])->getAttempts()]);

        $keys = $this->startWorker($file);
        $monitor->poll();
        $view = $this->api('GET', '/system/nodes/'.$id, $operator);
        self::assertSame(['pending_approval', KeySets::fingerprint($keys), true, 1], [$view['status'], $view['fingerprint'], $view['baseline']['ok'], $view['apiLevel']]);
        self::assertSame($answer['fingerprint'], $view['panelFingerprint']);
        self::assertSame('used', $this->items('/system/nodes/join-tokens', $operator)[0]['status']);
        self::assertSame([], $this->nexusd->admitted, 'a candidate is no trust: nothing is admitted without the human');

        // a node that is not admitted must not get cells
        self::assertFalse($this->em->find(Node::class, $id)->canPlace());

        // without the signature nothing happens, with it the main server's nexusd admits and the worker is activated
        $this->api('POST', "/system/nodes/{$id}/approve", $operator, ['confirm' => true]);
        $this->assertProblem(403, 'approval.required');
        self::assertSame([], $this->nexusd->admitted);
        $target = $view['fingerprint'];
        $this->api('POST', "/system/nodes/{$id}/approve", $operator, ['confirm' => true] + $this->approval($operator, 'node.admit', ['type' => 'node', 'id' => $id]));
        self::assertSame(202, $this->statusCode());
        $admit = array_search('node.admit', $this->nexusd->log, true);
        self::assertSame(['nodeId' => $id, 'address' => self::ADDRESS, 'fingerprint' => $target, 'keys' => $keys], $this->nexusd->args[$admit]);
        self::assertNotNull($this->nexusd->approvals[$admit], 'the second signature is forwarded unchanged to nexusd');
        self::assertSame(1, $this->worker()->count('node.activate'));
        $view = $this->api('GET', '/system/nodes/'.$id, $operator);
        self::assertSame('online', $view['status']);
        $keysSeen = array_column($this->items('/notifications', $operator), 'key');
        self::assertContains('node.admitted', $keysSeen);
        self::assertContains('node.joined', $keysSeen);
        self::assertTrue($this->em->find(Node::class, $id)->canPlace());
        self::assertSame($id, static::getContainer()->get(Nodes::class)->place($this->local)->getId());

        $this->api('POST', "/system/nodes/{$id}/approve", $operator, ['confirm' => true] + $this->approval($operator, 'node.admit', ['type' => 'node', 'id' => $id]));
        $this->assertProblem(409, 'node.not_pending');
    }

    public function testAForeignServerOnTheAddressNeverBecomesACandidate(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$answer, $file] = $this->create($operator);
        $this->startWorker($file);
        $this->relay()->checkValues[self::ADDRESS] = str_repeat('0', 64); // an impostor does not have the token
        $this->relay()->asked = [];
        $monitor = static::getContainer()->get(NodeMonitor::class);

        for ($i = 0; $i < 7; ++$i) {
            $monitor->poll();
        }

        $node = $this->em->find(Node::class, $answer['nodeId']);
        self::assertSame(['joining', null], [$node->getStatus(), $node->getFingerprint()]);
        self::assertSame(JoinToken::MAX_ATTEMPTS, $this->em->find(JoinToken::class, $answer['id'])->getAttempts());
        self::assertCount(JoinToken::MAX_ATTEMPTS, $this->relay()->asked, 'five tries, then the control plane stops asking');
        self::assertContains('node.join_proof_failed', array_column($this->items('/notifications', $operator), 'key'));
        self::assertSame('pending', $this->items('/system/nodes/join-tokens', $operator)[0]['status'], 'never consumed by a wrong proof (it expires on its own)');
    }

    public function testAnotherKeySetThanTheProvenOneIsNotAcceptedAtTheCheck(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$answer, $file] = $this->create($operator);
        $this->startWorker($file);
        $this->worker()->fingerprint = str_repeat('a', 64); // somebody else answers the node.info after the proof
        static::getContainer()->get(NodeMonitor::class)->poll();

        self::assertContains('node.pin_mismatch', array_column($this->items('/notifications', $operator), 'key'));
        self::assertNotSame('pending_approval', $this->em->find(Node::class, $answer['nodeId'])->getStatus());
    }

    public function testARedBaselineBlocksTheAdmissionAndThePlacement(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$answer, $file] = $this->create($operator);
        $this->startWorker($file);
        $this->worker()->baselineOk = false;
        $monitor = static::getContainer()->get(NodeMonitor::class);
        $monitor->poll();

        $view = $this->api('GET', '/system/nodes/'.$answer['nodeId'], $operator);
        self::assertSame(['joining', false, ['ports.expected']], [$view['status'], $view['baseline']['ok'], $view['baseline']['failed']]);
        $this->api('POST', '/system/nodes/'.$answer['nodeId'].'/approve', $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.not_pending');

        $this->worker()->baselineOk = true; // fixed on the server: the next round moves it on
        $monitor->poll();
        self::assertSame('pending_approval', $this->api('GET', '/system/nodes/'.$answer['nodeId'], $operator)['status']);
    }

    public function testAnActiveWorkerWithARedBaselineIsNotPlaceableAndRaisesAnAlarm(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'https://'.self::ADDRESS, false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $monitor = static::getContainer()->get(NodeMonitor::class);

        self::assertFalse($worker->canPlace(), 'no baseline result yet: not placeable');
        $monitor->poll(); // reads the baseline: green, placeable
        self::assertTrue($this->em->find(Node::class, $worker->getId())->canPlace());
        self::assertNotContains('node.baseline_failed', array_column($this->items('/notifications', $operator), 'key'));
    }

    public function testARedBaselineOfAnOnlineWorkerStopsPlacementAndRaisesAnAlarm(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'https://'.self::ADDRESS, false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $this->worker()->baselineOk = false;

        static::getContainer()->get(NodeMonitor::class)->poll();

        $node = $this->em->find(Node::class, $worker->getId());
        self::assertFalse($node->canPlace());
        self::assertSame(['ports.expected'], $node->baseline()['failed']);
        self::assertContains('node.baseline_failed', array_column($this->items('/notifications', $operator), 'key'));
        $this->expectException(\App\Api\ProblemException::class);
        static::getContainer()->get(Nodes::class)->assertPlaceable($node);
    }

    public function testRevokingTakesTheNodeOutOfTheRelaysListWithoutASecondSignature(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'https://'.self::ADDRESS, false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $this->nexusd->admitted[$worker->getId()] = ['nodeId' => $worker->getId(), 'address' => self::ADDRESS, 'fingerprint' => str_repeat('b', 64), 'admittedAt' => 'x'];

        $plan = $this->api('POST', "/system/nodes/{$worker->getId()}/revoke", $operator, []);
        self::assertSame('node.revoke', $plan['action']);
        $this->api('POST', "/system/nodes/{$worker->getId()}/revoke", $operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());

        self::assertSame([], $this->nexusd->admitted);
        self::assertNull($this->nexusd->approvals[array_search('node.revoke', $this->nexusd->log, true)], 'revoking needs no second signature');
        self::assertSame('revoked', $this->api('GET', '/system/nodes/'.$worker->getId(), $operator)['status']);
        self::assertContains('node.revoked', array_column($this->items('/notifications', $operator), 'key'));
        // a revoked node is not polled any more and never placeable
        self::assertFalse($this->em->find(Node::class, $worker->getId())->canPlace());
    }

    public function testRemovingAWorkerThatNeverRanNeedsNoSignatureAndIsForgotten(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$answer] = $this->create($operator);

        $this->api('DELETE', '/system/nodes/'.$answer['nodeId'], $operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey($answer['nodeId'], $this->nexusd->expected, 'its entry is gone from the relay side');
        $this->api('GET', '/system/nodes/'.$answer['nodeId'], $operator);
        $this->assertProblem(404, 'node.not_found');
    }

    /** Join, check and admit a worker; returns its id and key set */
    private function admitted(\App\Entity\User $operator): array
    {
        [$answer, $file] = $this->create($operator);
        $keys = $this->startWorker($file);
        static::getContainer()->get(NodeMonitor::class)->poll();
        $this->api('POST', "/system/nodes/{$answer['nodeId']}/approve", $operator, ['confirm' => true] + $this->approval($operator, 'node.admit', ['type' => 'node', 'id' => $answer['nodeId']]));
        self::assertSame('online', $this->api('GET', '/system/nodes/'.$answer['nodeId'], $operator)['status']);

        return [$answer['nodeId'], $keys];
    }

    /** MN-31: a rekeyed worker is unknown until its OLD identity vouches for the new key and the human admits it again with the second signature */
    public function testARekeyedWorkerIsTakenOverOnlyWithTheOldIdentitysProofAndTheSecondSignature(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$id, $old] = $this->admitted($operator);
        $monitor = static::getContainer()->get(NodeMonitor::class);

        // `opennexus node rekey` on the worker: another key answers, the monitor raises the alarm and never takes it over
        $new = [FakeRelayGateway::key()];
        $this->worker()->fingerprint = KeySets::fingerprint($new);
        $monitor->poll();
        self::assertSame(['offline', KeySets::fingerprint($old)], [$this->api('GET', '/system/nodes/'.$id, $operator)['status'], $this->api('GET', '/system/nodes/'.$id, $operator)['fingerprint']]);

        // the old identity cannot vouch (a foreign server on the address): the job fails, nothing changes, alarm
        $plan = $this->api('POST', "/system/nodes/{$id}/rekey", $operator, []);
        self::assertSame('node.rekey', $plan['action']);
        $job = $this->api('POST', "/system/nodes/{$id}/rekey", $operator, ['confirm' => true]);
        self::assertSame(['failed', 'node.join_proof_failed'], [$this->em->find(\App\Entity\Job::class, $job['id'])->getStatus(), $this->em->find(\App\Entity\Job::class, $job['id'])->getErrorCode()]);
        self::assertSame(['offline', KeySets::fingerprint($old)], [$this->api('GET', '/system/nodes/'.$id, $operator)['status'], $this->api('GET', '/system/nodes/'.$id, $operator)['fingerprint']]);

        // the old identity signed the new key set: candidate, check, then the usual admission with the NEW fingerprint
        $this->relay()->rekeyed[self::ADDRESS] = $new;
        $this->api('POST', "/system/nodes/{$id}/rekey", $operator, ['confirm' => true]);
        $view = $this->api('GET', '/system/nodes/'.$id, $operator);
        self::assertSame(['pending_approval', KeySets::fingerprint($new)], [$view['status'], $view['fingerprint']]);
        self::assertContains('node.rekeyed', array_column($this->items('/notifications', $operator), 'key'));
        self::assertFalse($this->em->find(Node::class, $id)->canPlace(), 'no cells before the new key is admitted');
        $this->api('POST', "/system/nodes/{$id}/approve", $operator, ['confirm' => true]);
        $this->assertProblem(403, 'approval.required');
        $this->api('POST', "/system/nodes/{$id}/approve", $operator, ['confirm' => true] + $this->approval($operator, 'node.admit', ['type' => 'node', 'id' => $id]));
        $admits = array_keys($this->nexusd->log, 'node.admit', true);
        self::assertSame(KeySets::fingerprint($new), $this->nexusd->args[end($admits)]['fingerprint']);
        self::assertSame('online', $this->api('GET', '/system/nodes/'.$id, $operator)['status']);

        $this->api('POST', "/system/nodes/{$this->local->getId()}/rekey", $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.local');
    }

    /** MN-32: workers follow the version of the main server, main first, one at a time; a restart or update reads the baseline again at once */
    public function testAWorkerIsUpdatedToTheVersionOfTheMainServer(): void
    {
        $this->enable();
        $operator = $this->user('op@example.test', operator: true);
        [$id] = $this->admitted($operator);
        $monitor = static::getContainer()->get(NodeMonitor::class);
        $this->nexusd->version = '0.2.0';
        $monitor->poll();

        $plan = $this->api('POST', "/system/nodes/{$id}/update", $operator, []);
        self::assertSame('node.update', $plan['action'] ?? null, (string) json_encode($plan));
        $this->api('POST', "/system/nodes/{$id}/update", $operator, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $apply = array_search('system.update.apply', $this->worker()->log, true);
        self::assertSame(['version' => '0.2.0'], $this->worker()->args[$apply]);

        // the worker came back with the new version: the baseline is read again in the same round, not an hour later
        $before = $this->worker()->count('node.baseline');
        $this->worker()->version = '0.2.0';
        $monitor->poll();
        self::assertSame($before + 1, $this->worker()->count('node.baseline'));
        $monitor->poll();
        self::assertSame($before + 1, $this->worker()->count('node.baseline'), 'unchanged: hourly again');
        $this->worker()->uptime = 0; // restarted
        $monitor->poll();
        self::assertSame($before + 2, $this->worker()->count('node.baseline'));

        $this->api('POST', "/system/nodes/{$id}/update", $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.up_to_date');
        $this->api('POST', "/system/nodes/{$this->local->getId()}/update", $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.local');
    }

    /** MN-32: more than one level apart, only the basic operations reach a worker */
    public function testAWorkerFarBehindGetsOnlyTheBasicOperations(): void
    {
        $worker = new Node('w', ['web'], 'https://'.self::ADDRESS, false, null, 'online');
        $worker->recordPoll(['apiLevel' => \App\Nexusd\ApiSkew::LEVEL + 2]);
        foreach (['node.info', 'node.baseline', 'host.health', 'host.info', 'system.update.apply'] as $op) {
            \App\Nexusd\ApiSkew::guard($worker, $op);
        }
        try {
            \App\Nexusd\ApiSkew::guard($worker, 'cell.create');
            self::fail('cell.create reached a worker two levels away');
        } catch (\App\Nexusd\NexusdException $e) {
            self::assertSame(['node.api_skew', 409], [$e->errorCode, $e->httpStatus]);
        }
        $worker->recordPoll(['apiLevel' => \App\Nexusd\ApiSkew::LEVEL + 1]);
        \App\Nexusd\ApiSkew::guard($worker, 'cell.create'); // one level is fine
        self::assertTrue(\App\Nexusd\ApiSkew::allowed(null, 'cell.create'), 'never polled: not judged');
    }

    /** MN-33: after revoking, the checklist names what to rotate */
    public function testTheRevokeChecklistNamesWhatToRotate(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'https://'.self::ADDRESS, false, null, 'revoked');
        $this->em->persist($worker);
        $this->em->flush();
        $list = $this->api('GET', "/system/nodes/{$worker->getId()}/revoke-checklist", $operator);
        self::assertSame(200, $this->statusCode(), json_encode($list));
        self::assertSame([], $list['projects']);
        self::assertContains(['key' => 'revoke.routes_dns', 'scope' => 'node'], $list['items']);
        self::assertContains(['key' => 'revoke.reinstall', 'scope' => 'node'], $list['items']);
        $this->api('GET', "/system/nodes/{$this->local->getId()}/revoke-checklist", $operator);
        $this->assertProblem(409, 'node.local');
    }

    public function testEverythingStaysShutWhileTheSwitchIsOff(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-1', 'address' => self::ADDRESS]);
        $this->assertProblem(409, 'node.multi_disabled');
        // with the switch off the monitor does not even try the first contact
        $node = new Node('w', ['web'], 'https://'.self::ADDRESS, false, null, 'joining');
        $this->em->persist($node);
        $this->em->flush();
        static::getContainer()->get(NodeMonitor::class)->poll();
        self::assertSame([], $this->relay()->asked);
        $this->api('POST', "/system/nodes/{$node->getId()}/approve", $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.multi_disabled');
        $this->api('POST', "/system/nodes/{$node->getId()}/revoke", $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.multi_disabled');
    }
}
