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
    /** @return array{string, string} PEM public key and a WireGuard-looking key of a pretend worker */
    private function workerKeys(): array
    {
        return [openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]))['key'], base64_encode(str_repeat('w', 32))];
    }

    /** @return array<string, mixed> */
    private function register(string $token, string $key, string $wg): array
    {
        return $this->api('POST', '/nodes/register', null, ['token' => $token, 'nexusdPublicKey' => $key, 'wireguardPublicKey' => $wg, 'hostname' => 'x']);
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

    public function testJoinTokenIsShownOnceAndConsumedOnce(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $created = $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-1', 'roles' => ['web', 'db'], 'expiresInMinutes' => 30]);
        self::assertSame(201, $this->statusCode());
        self::assertStringStartsWith('nxjt_', $created['token']);
        self::assertSame('nexusd join --panel http://localhost --token '.$created['token'], $created['installCommand']);
        $listed = $this->items('/system/nodes/join-tokens', $operator);
        self::assertSame('pending', $listed[0]['status']);
        self::assertStringNotContainsString($created['token'], json_encode($listed));
        self::assertStringNotContainsString($created['token'], (string) $this->em->getConnection()->fetchOne('SELECT token_hash FROM join_tokens'));

        [$key, $wg] = $this->workerKeys();
        $registered = $this->register($created['token'], $key, $wg);
        self::assertSame(201, $this->statusCode(), json_encode($registered));
        self::assertSame(['worker-1', ['web', 'db']], [$registered['name'], $registered['roles']]);
        self::assertSame('10.77.0.2/32', $registered['wireguard']['address']);
        self::assertSame('10.77.0.2:7701', $registered['nexusdListen']);
        self::assertStringContainsString('BEGIN PUBLIC KEY', $registered['controlPlanePublicKey']);
        self::assertSame('joining', $this->api('GET', '/system/nodes/'.$registered['nodeId'], $operator)['status']);
        self::assertSame('used', $this->items('/system/nodes/join-tokens?status=used', $operator)[0]['status']);

        $this->register($created['token'], $key, $wg);
        $this->assertProblem(401, 'jointoken.used');
        $this->register('nxjt_unknown', $key, $wg);
        $this->assertProblem(401, 'jointoken.invalid');
        $this->register($created['token'], 'not a key', $wg);
        self::assertSame(422, $this->statusCode());
        $second = $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker-2']);
        $this->register($second['token'], $key, 'short');
        self::assertSame(422, $this->statusCode());
    }

    public function testRevokedAndExpiredTokensAreRefused(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        [$key, $wg] = $this->workerKeys();
        $revoked = $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'w1']);
        $this->api('DELETE', '/system/nodes/join-tokens/'.$revoked['id'], $operator);
        self::assertSame(204, $this->statusCode());
        $this->register($revoked['token'], $key, $wg);
        $this->assertProblem(401, 'jointoken.invalid');

        $expired = $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'w2']);
        $this->em->getConnection()->executeStatement('UPDATE join_tokens SET expires_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $expired['id']]);
        $this->register($expired['token'], $key, $wg);
        $this->assertProblem(401, 'jointoken.expired');
        $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'w3', 'expiresInMinutes' => 1]);
        self::assertSame(422, $this->statusCode());
        $this->api('DELETE', '/system/nodes/join-tokens/unknown', $operator);
        $this->assertProblem(404, 'jointoken.not_found');
    }

    public function testMonitorCompletesTheJoinWithKeyPinning(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        [$key, $wg] = $this->workerKeys();
        $token = $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker']);
        $node = $this->register($token['token'], $key, $wg);
        $worker = $this->fleet->at('http://10.77.0.2:7701');
        $monitor = static::getContainer()->get(NodeMonitor::class);

        // not joined yet: the worker only answers node.info
        $worker->publicKey = $key;
        $worker->joined = false;
        $monitor->poll();
        self::assertSame('joining', $this->api('GET', '/system/nodes/'.$node['nodeId'], $operator)['status']);

        $worker->joined = true;
        $monitor->poll();
        $view = $this->api('GET', '/system/nodes/'.$node['nodeId'], $operator);
        self::assertSame(['online', true, 'fake'], [$view['status'], $view['healthy'], $view['backend']]);
        self::assertContains('node.joined', array_column($this->items('/notifications', $operator), 'key'));
        self::assertSame('10.77.0.2:7701', $view['address']);
    }

    public function testAWorkerWithAnotherIdentityNeverComesOnline(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        [$key, $wg] = $this->workerKeys();
        $token = $this->api('POST', '/system/nodes/join-tokens', $operator, ['name' => 'worker']);
        $node = $this->register($token['token'], $key, $wg);
        $this->fleet->at('http://10.77.0.2:7701')->publicKey = $this->workerKeys()[0]; // someone else answers on that address

        static::getContainer()->get(NodeMonitor::class)->poll();

        self::assertSame('joining', $this->api('GET', '/system/nodes/'.$node['nodeId'], $operator)['status']);
        $offline = array_values(array_filter($this->items('/notifications', $operator), static fn ($n) => $n['key'] === 'node.offline'));
        self::assertSame('key_mismatch', $offline[0]['params']['reason']);
    }

    public function testNodeGoesOfflineAfterThreeMissedPollsAndRecovers(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, null, '10.77.0.2', 'online');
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
        $worker = new Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, null, '10.77.0.2', 'online');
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
