<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\JoinToken;
use App\Entity\Node;
use App\Nexusd\NexusdException;
use App\Node\NodeMonitor;
use App\Tests\ApiTestCase;

final class NodeTest extends ApiTestCase
{
    private function workerKey(): string
    {
        return openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]))['key'];
    }

    public function testTheLocalNodeIsRegisteredFromNexusdUrl(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $nodes = $this->items('/system/nodes', $operator);

        self::assertCount(1, $nodes);
        self::assertSame(['local', 'online', true, null], [$nodes[0]['name'], $nodes[0]['status'], $nodes[0]['local'], $nodes[0]['address']]);
        self::assertContains('web', $nodes[0]['roles']);
        $this->api('DELETE', '/system/nodes/'.$nodes[0]['id'], $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.local');
    }

    /** ADR-0029, MN-00: the old join path is shut down until phase 2 is accepted. */
    public function testTheOldJoinPathIsShutDown(): void
    {
        $operator = $this->user('op@example.test', operator: true);

        $this->api('POST', '/nodes/register', null, ['token' => 'nxjt_x', 'nexusdPublicKey' => $this->workerKey()]);
        self::assertSame(404, $this->statusCode());

        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-1', 'address' => '203.0.113.7:7701']);
        $this->assertProblem(409, 'node.multi_disabled');
        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-1', 'roles' => ['web', 'db'], 'expiresInMinutes' => 30]);
        $this->assertProblem(409, 'node.multi_disabled'); // also for the old request shape: nothing is created
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM join_tokens'));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nodes'));
        self::assertSame([], $this->items('/system/nodes/join-tokens', $operator));
    }

    public function testApproveAndRevokeAreShutDownToo(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'http://203.0.113.7:7701', false, null, 'joining');
        $this->em->persist($worker);
        $this->em->flush();

        $this->api('POST', '/system/nodes/'.$worker->getId().'/approve', $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.multi_disabled');
        $this->api('POST', '/system/nodes/'.$worker->getId().'/revoke', $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.multi_disabled');
        $local = $this->items('/system/nodes', $operator)[0];
        $this->api('POST', '/system/nodes/'.$local['id'].'/revoke', $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.local');
        $this->api('POST', '/system/nodes/unknown/approve', $operator, ['confirm' => true]);
        $this->assertProblem(404, 'node.not_found');
    }

    public function testRevokingAJoinTokenStillWorks(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $token = new JoinToken('w1', ['web'], JoinToken::hash('nxjt_old'), new \DateTimeImmutable('+10 minutes'), 'op@example.test');
        $this->em->persist($token);
        $this->em->flush();
        self::assertSame('pending', $this->items('/system/nodes/join-tokens', $operator)[0]['status']);
        $this->api('DELETE', '/system/nodes/join-tokens/'.$token->getId(), $operator);
        self::assertSame(204, $this->statusCode());
        self::assertSame('revoked', $this->items('/system/nodes/join-tokens', $operator)[0]['status']);
        $this->api('DELETE', '/system/nodes/join-tokens/unknown', $operator);
        $this->assertProblem(404, 'jointoken.not_found');
    }

    public function testMonitorCompletesTheJoinWithKeyPinning(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $key = $this->workerKey();
        $node = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, $key, 'joining');
        $this->em->persist($node);
        $this->em->flush();
        $worker = $this->fleet->at('http://10.77.0.2:7701');
        $monitor = static::getContainer()->get(NodeMonitor::class);

        // not joined yet: the worker only answers node.info
        $worker->publicKey = $key;
        $worker->joined = false;
        $monitor->poll();
        self::assertSame('joining', $this->api('GET', '/system/nodes/'.$node->getId(), $operator)['status']);

        $worker->joined = true;
        $monitor->poll();
        $view = $this->api('GET', '/system/nodes/'.$node->getId(), $operator);
        self::assertSame(['online', true, 'fake'], [$view['status'], $view['healthy'], $view['backend']]);
        self::assertContains('node.joined', array_column($this->items('/notifications', $operator), 'key'));
        self::assertSame('10.77.0.2:7701', $view['address']);
    }

    public function testAWorkerWithAnotherIdentityNeverComesOnline(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $node = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, $this->workerKey(), 'joining');
        $this->em->persist($node);
        $this->em->flush();
        $this->fleet->at('http://10.77.0.2:7701')->publicKey = $this->workerKey(); // someone else answers on that address

        static::getContainer()->get(NodeMonitor::class)->poll();

        self::assertSame('joining', $this->api('GET', '/system/nodes/'.$node->getId(), $operator)['status']);
        $offline = array_values(array_filter($this->items('/notifications', $operator), static fn ($n) => $n['key'] === 'node.offline'));
        self::assertSame('key_mismatch', $offline[0]['params']['reason']);
    }

    public function testNodeGoesOfflineAfterThreeMissedPollsAndRecovers(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $fake = $this->fleet->at($worker->getEndpoint());
        $monitor = static::getContainer()->get(NodeMonitor::class);
        $fake->failures['node.info'] = new NexusdException('nexusd.unavailable');

        $monitor->poll();
        $monitor->poll();
        self::assertSame('online', $this->api('GET', '/system/nodes/'.$worker->getId(), $operator)['status']);
        $monitor->poll();
        self::assertSame('offline', $this->api('GET', '/system/nodes/'.$worker->getId(), $operator)['status']);
        self::assertSame(['node.offline'], array_column($this->items('/notifications', $operator), 'key'));

        unset($fake->failures['node.info']);
        $monitor->poll();
        self::assertSame('online', $this->api('GET', '/system/nodes/'.$worker->getId(), $operator)['status']);
        self::assertContains('node.recovered', array_column($this->items('/notifications', $operator), 'key'));
    }

    public function testRenameRolesRemoveAndCells(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $environment = $this->environment($this->customer('Demo'), 'demo', null, $worker);

        $updated = $this->api('PATCH', '/system/nodes/'.$worker->getId(), $operator, ['name' => 'berlin-1', 'roles' => ['web', 'backup']]);
        self::assertSame(['berlin-1', ['web', 'backup']], [$updated['name'], $updated['roles']]);
        $this->api('PATCH', '/system/nodes/'.$worker->getId(), $operator, ['roles' => ['nope']]);
        self::assertSame(422, $this->statusCode());
        $local = $this->api('PATCH', '/system/nodes/'.$this->local->getId(), $operator, ['roles' => ['db']]);
        self::assertContains('web', $local['roles'], 'the local node keeps web');

        $cells = $this->items('/system/cells', $operator);
        self::assertSame([[$environment->cellId(), $worker->getId(), false]], array_map(static fn ($c) => [$c['name'], $c['nodeId'], $c['drift']], $cells));
        self::assertSame([], $this->items('/system/cells?nodeId='.$this->local->getId(), $operator));
        self::assertCount(1, $this->items('/system/nodes?role=backup', $operator));

        $this->api('DELETE', '/system/nodes/'.$worker->getId(), $operator, ['confirm' => true]);
        $this->assertProblem(409, 'node.not_empty');
        $this->em->clear();
        $this->api('POST', "/projects/{$environment->projectId()}/move", $operator, ['nodeId' => $this->local->getId(), 'confirm' => true]);
        $this->api('DELETE', '/system/nodes/'.$worker->getId(), $operator, ['confirm' => true]);
        $this->assertProblem(403, 'approval.required'); // removing a server needs a human's second signature
        $this->api('DELETE', '/system/nodes/'.$worker->getId(), $operator, ['confirm' => true] + $this->approval($operator, 'node.decommission', ['type' => 'node', 'id' => $worker->getId()]));
        self::assertSame(202, $this->statusCode());
        self::assertSame(1, $this->fleet->at($worker->getEndpoint())->count('node.decommission'));
        $this->api('GET', '/system/nodes/'.$worker->getId(), $operator);
        $this->assertProblem(404, 'node.not_found');
    }

    public function testStrayAndMissingCellsAreDrift(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $missing = $this->environment($this->customer('Demo'), 'missing');
        unset($this->nexusd->cells[$missing->cellId()]);
        $this->nexusd->cells['stray'] = ['name' => 'stray', 'state' => 'running', 'isolation' => 'standard', 'limits' => []];

        $drifting = $this->items('/system/cells?drift=true&sort=name', $operator);
        self::assertSame([$missing->cellId(), 'stray'], array_column($drifting, 'name'));
        self::assertSame(['absent', 'present'], [$drifting[1]['desired'], $drifting[0]['desired']]);
        self::assertSame([$missing->getId(), $missing->getProject()->getId()], [$drifting[0]['environmentId'], $drifting[0]['projectId']]);
    }
}
