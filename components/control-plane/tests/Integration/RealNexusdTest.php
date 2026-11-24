<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Environment;
use App\Nexusd\Actor;
use App\Nexusd\HttpNexusdClients;
use App\Nexusd\NexusdClientInterface;
use App\Nexusd\NexusdException;
use App\Nexusd\Signer;
use App\Tests\ApiTestCase;

/**
 * Optional suite against the REAL nexusd: builds `../nexusd` (needs `go`), starts it with the fake backend on a free port with
 * temporary state and keys, and runs one full flow through the control plane: subscription, project, environment, service
 * deployment (verified), domain route, backup, restore plan with impact, soft delete, undelete. Skipped without `go`;
 * a step whose operation the nexusd of this branch does not know yet is skipped with a message.
 */
final class RealNexusdTest extends ApiTestCase
{
    private static ?string $dir = null;
    /** @var resource|null */
    private static $process = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!is_executable(trim((string) shell_exec('command -v go')))) {
            self::markTestSkipped('go is not installed: the real nexusd cannot be built');
        }
        self::$dir = sys_get_temp_dir().'/nexus-real-'.bin2hex(random_bytes(4));
        mkdir(self::$dir.'/state', 0o700, true);
        $source = dirname(__DIR__, 4).'/components/nexusd';
        $binary = self::$dir.'/nexusd';
        exec('cd '.escapeshellarg($source).' && CGO_ENABLED=0 go build -trimpath -o '.escapeshellarg($binary).' ./cmd/nexusd 2>&1', $out, $code);
        $code === 0 || self::markTestSkipped('nexusd does not build here: '.implode("\n", $out));
        exec(escapeshellarg($binary).' keygen --out '.escapeshellarg(self::$dir.'/keys').' 2>&1', $out, $code);
        $code === 0 || self::markTestSkipped('keygen failed');

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$process = proc_open(
            [$binary, '--backend', 'fake', '--listen', '127.0.0.1:'.self::$port, '--state-dir', self::$dir.'/state', '--trusted-keys', self::$dir.'/keys/nexusd-client.pub', '--approvers', self::$dir.'/approvers.json'],
            [['file', '/dev/null', 'r'], ['file', self::$dir.'/nexusd.log', 'w'], ['file', self::$dir.'/nexusd.log', 'a']],
            $pipes,
        );
        for ($i = 0; $i < 50 && @file_get_contents('http://127.0.0.1:'.self::$port.'/v1/health') === false; ++$i) {
            usleep(100_000);
        }
        @file_get_contents('http://127.0.0.1:'.self::$port.'/v1/health') !== false || self::markTestSkipped('nexusd did not start: '.(string) @file_get_contents(self::$dir.'/nexusd.log'));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$process !== null) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
        self::$dir !== null && exec('rm -rf '.escapeshellarg(self::$dir));
    }

    protected function setUp(): void
    {
        foreach (['NEXUS_ORIGIN' => 'https://panel.example.test', 'NEXUS_RP_ID' => 'panel.example.test'] as $n => $v) { // the approvers of the node know this panel
            $_ENV[$n] = $_SERVER[$n] = $v;
            putenv($n.'='.$v);
        }
        $_ENV['NEXUSD_URL'] = $_SERVER['NEXUSD_URL'] = 'http://127.0.0.1:'.self::$port;
        putenv('NEXUSD_URL='.$_ENV['NEXUSD_URL']);
        parent::setUp();
        copy(self::$dir.'/keys/nexusd-client.key', $this->feedDir.'/nexusd.key'); // the key nexusd trusts
        $container = static::getContainer();
        $this->fleet->delegateTo(new HttpNexusdClients($container->get(Signer::class), $container->get(Actor::class)));
    }

    protected function tearDown(): void
    {
        putenv('NEXUSD_URL');
        unset($_ENV['NEXUSD_URL'], $_SERVER['NEXUSD_URL']);
        parent::tearDown();
    }

    private function nexusd(): NexusdClientInterface
    {
        return $this->fleet->for($this->local);
    }

    /** @return array<string, mixed> */
    private function cells(): array
    {
        return array_column($this->nexusd()->call('cell.list')['cells'], null, 'name');
    }

    public function testFullFlowAgainstTheRealNexusd(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $customer = $this->customer('Demo GmbH', $owner);
        $plan = $this->plan('Real', selfService: true);

        try {
            $this->nexusd()->call('host.health');
        } catch (NexusdException $e) {
            self::markTestSkipped("the nexusd of this branch does not accept the control plane's requests yet ({$e->errorCode})");
        }

        // subscription -> project -> production environment (cell `c-<ulid>`)
        $job = $this->api('POST', '/subscriptions', $owner, ['customerId' => $customer->getId(), 'planId' => $plan->getId(), 'name' => 'Demo', 'initialProject' => ['name' => 'Website']]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $project = $this->items("/subscriptions/{$job['resource']['id']}/projects", $owner)[0];
        self::assertSame('active', $project['status'], json_encode($this->api('GET', '/jobs?type=project.*', $operator)));
        $environment = $this->items("/projects/{$project['id']}/environments", $owner)[0];
        self::assertMatchesRegularExpression('/^c-[0-9a-hjkmnp-tv-z]{26}$/', $environment['cellId']);
        self::assertSame('running', $this->cells()[$environment['cellId']]['state']);
        self::assertSame($environment['cellId'], $this->cells()[$environment['cellId']]['name']);

        // service deployment with health check and observation, then the route of its platform address
        $created = $this->api('POST', "/environments/{$environment['id']}/services", $owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        self::assertSame('succeeded', $this->api('GET', '/jobs/'.$created['id'], $owner)['status'], json_encode($this->api('GET', '/jobs/'.$created['id'], $owner)));
        $service = $this->api('GET', '/services/'.$created['resource']['id'], $owner);
        self::assertSame('online', $service['status']);
        $deployment = $this->items("/services/{$service['id']}/deployments", $owner)[0];
        self::assertSame(['succeeded', 'passing'], [$deployment['status'], $deployment['health']['status']]);
        $routes = $this->nexusd()->call('route.list')['routes'];
        self::assertSame(['web.website.nexus.localhost'], array_column($routes, 'host'));
        self::assertSame('s-'.strtolower($service['id']), $routes[0]['service'], 'routes name the stable service id, never the display name (N14)');
        self::assertSame($service['url'], 'https://web.website.nexus.localhost');

        // renaming changes nothing in nexusd
        $this->api('PATCH', '/projects/'.$project['id'], $owner, ['name' => 'Umbenannt', 'slug' => 'umbenannt']);
        $this->api('PATCH', "/services/{$service['id']}", $owner, ['website' => ['runtime' => 'php']]);
        self::assertSame(200, $this->statusCode());
        self::assertSame('s-'.strtolower($service['id']), $this->nexusd()->call('route.list')['routes'][0]['service']);

        // backup, restore plan with impact
        $backup = $this->api('POST', "/environments/{$environment['id']}/backups", $owner, ['label' => 'before']);
        $backup = $this->api('GET', '/backups/'.$backup['resource']['id'], $owner);
        self::assertSame(['ready', 'crash'], [$backup['status'], $backup['consistency']], 'no database: no hook needed'); // consistency of a cell without databases
        $restore = $this->api('POST', "/backups/{$backup['id']}/restore", $owner);
        self::assertSame(200, $this->statusCode());
        self::assertContains('plan.backup_before', array_column($restore['steps'], 'key'));
        self::assertIsArray($restore['impact'], 'snapshot.diff of the real nexusd');
        self::assertTrue($restore['impact']['preRestoreBackup']);

        // soft delete and undelete
        $this->api('DELETE', '/projects/'.$project['id'], $owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('pending_deletion', $this->cells()[$environment['cellId']]['state']);
        self::assertNotNull($this->cells()[$environment['cellId']]['purgeAfter']);
        self::assertSame('pending_deletion', $this->api('GET', '/projects/'.$project['id'], $owner)['status']);
        $this->api('POST', '/projects/'.$project['id'].'/undelete', $owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame('running', $this->cells()[$environment['cellId']]['state']);
        self::assertSame('active', $this->api('GET', '/projects/'.$project['id'], $owner)['status']);
        self::assertSame('active', $this->em->find(Environment::class, $environment['id'])->getStatus());
    }

    /**
     * The second signature end to end against the real nexusd: the control plane stores the challenge, a (software) passkey registered as approver on the node signs it,
     * nexusd verifies. Operation, target and `notAfter` are bound; a signature for another target, another operation or a stretched deadline is refused, and so is a replay.
     */
    public function testSecondSignatureIsBoundToOperationTargetAndDeadlineAtTheRealNexusd(): void
    {
        $owner = $this->user('approver@example.test');
        $environment = $this->environment($this->customer('Approve GmbH', $owner), 'one');
        $other = $this->environment($this->customer('Other GmbH', $this->user('o2@example.test')), 'two');
        try {
            $this->nexusd()->call('host.health');
        } catch (NexusdException $e) {
            self::markTestSkipped("the nexusd of this branch does not accept the control plane's requests yet ({$e->errorCode})");
        }
        $key = $this->authenticator($owner);
        file_put_contents(self::$dir.'/approvers.json', json_encode([['name' => 'Test', 'credentialId' => $key->credentialId, 'publicKey' => $key->publicKeyPem(), 'rpId' => $key->rpId, 'origin' => $key->origin]]));
        $approvals = static::getContainer()->get(\App\Auth\Approvals::class);
        $envelope = fn (string $op, array $target, string $cell): array => $approvals->envelope(\App\Api\Body::of(['approval' => $key->approve($this, $owner, $op, $target)]), $owner, $op, $cell);
        $purge = fn (array $approval, string $cell) => $this->nexusd()->call('cell.purge', ['name' => $cell], null, $approval);
        $code = static function (callable $run): string {
            try {
                $run();
            } catch (NexusdException $e) {
                return $e->errorCode;
            }

            return 'accepted';
        };
        $this->nexusd()->call('cell.delete', ['name' => $environment->cellId()]);
        $this->nexusd()->call('cell.delete', ['name' => $other->cellId()]);
        $target = ['type' => 'environment', 'id' => $environment->getId()];

        // the right signature passes the approval check (the grace period of the real nexusd then stops the purge itself)
        $good = $envelope('cell.purge', $target, $environment->cellId());
        self::assertSame('cell.grace_period_active', $code(fn () => $purge($good, $environment->cellId())));
        self::assertSame('approval.invalid', $code(fn () => $purge($good, $environment->cellId())), 'a replay of the same nonce');
        // another target
        $forOne = $envelope('cell.purge', $target, $environment->cellId());
        self::assertSame('approval.invalid', $code(fn () => $purge($forOne, $other->cellId())), 'a signature for one cell does not purge another');
        // the challenge names the node: the digest uses the id this very nexusd reports (ADR-0017 no. 1) ...
        $nodeId = $this->nexusd()->call('node.info')['nodeId'];
        $fresh = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => $target]);
        self::assertSame(\App\Auth\Approvals::digest('cell.purge', $nodeId, $environment->cellId(), $fresh['nonce'], $fresh['expiresAt']), $fresh['digest']);
        // ... and an approval signed for another node is refused by this one
        $foreign = ['optionsId' => $fresh['optionsId'], 'credential' => $key->assertion(\App\Auth\Approvals::digest('cell.purge', 'node_0000000000000000', $environment->cellId(), $fresh['nonce'], $fresh['expiresAt']))];
        $foreignEnvelope = $approvals->envelope(\App\Api\Body::of(['approval' => $foreign]), $owner, 'cell.purge', $environment->cellId());
        self::assertSame('approval.invalid', $code(fn () => $purge($foreignEnvelope, $environment->cellId())), 'an approval made for another node');
        // a stretched deadline: notAfter is part of the challenge
        $stretched = $envelope('cell.purge', $target, $environment->cellId());
        $stretched['notAfter'] = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
        self::assertSame('approval.invalid', $code(fn () => $purge($stretched, $environment->cellId())));
        self::assertSame('approval.required', $code(fn () => $this->nexusd()->call('cell.purge', ['name' => $environment->cellId()])));
        // another operation: the control plane does not even relay it
        $decommission = $key->approve($this, $owner, 'cell.purge', $target);
        try {
            $approvals->fromAssertion($decommission, $owner, 'snapshot.delete', $environment->cellId().'/snap-1');
            self::fail('an assertion made for another operation must be refused');
        } catch (\App\Api\ProblemException $e) {
            self::assertSame('approval.invalid', $e->errorCode);
        }
    }
}
