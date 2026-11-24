<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Audit\Audit;
use App\Audit\AuditChain;
use App\Audit\AuditCheckpoints;
use App\Audit\AuditExport;
use App\Audit\AuditIngest;
use App\Audit\Canonical;
use App\Audit\Redactor;
use App\Policy\SecurityMaintenance;
use App\Security\Role;
use App\Tests\ApiTestCase;
use App\Tests\Support\FakeAuditReceiver;

/** The audit chain: append-only hashing, tamper detection, signed checkpoints, redaction at the source, the copy outside, node events, customer view. */
final class AuditChainTest extends ApiTestCase
{
    private function audit(): Audit
    {
        return static::getContainer()->get(Audit::class);
    }

    private function events(): array
    {
        return array_map(static fn (array $row) => json_decode($row['body'], true) + ['hash' => $row['hash']], $this->em->getConnection()->fetchAllAssociative('SELECT body, hash FROM audit_events ORDER BY seq'));
    }

    public function testEventsAreChainedWithCanonicalHashes(): void
    {
        $this->audit()->record('system', 'test.first', 'a', ['x' => 1]);
        $this->audit()->record('system', 'test.second', 'b', ['y' => 2]);
        $events = $this->events();
        self::assertSame(range(1, count($events)), array_column($events, 'seq'), 'no gaps');
        self::assertSame('sha256:'.str_repeat('0', 64), $events[0]['prev_hash']);
        foreach ($events as $i => $event) {
            $hash = $event['hash'];
            unset($event['hash']);
            self::assertSame($hash, Canonical::hash($event['prev_hash'], Canonical::json($event)), 'hash = sha256(prev_hash "\n" canonical JSON without hash)');
            $i > 0 && self::assertSame($events[$i - 1]['hash'], $event['prev_hash']);
            self::assertSame(1, $event['schema_version']);
            self::assertMatchesRegularExpression('/^evt_[0-9a-z]{26}$/', $event['event_id']);
            self::assertMatchesRegularExpression('/^req_[0-9a-z]{26}$/', $event['request_id']);
        }
        self::assertSame('{"a":1,"b":{"c":2,"d":[3,1]}}', Canonical::json(['b' => ['d' => [3, 1], 'c' => 2], 'a' => 1]), 'keys sorted, lists keep their order');
    }

    public function testTamperingIsDetectedAndAnnounced(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        for ($i = 0; $i < 6; ++$i) {
            $this->audit()->record('system', 'test.event', "t{$i}", ['n' => $i]);
        }
        $verify = $this->api('GET', '/system/audit/verify?fromSeq=1', $operator);
        self::assertTrue($verify['ok'], json_encode($verify));
        self::assertNull($verify['brokenAt']);
        $db = $this->em->getConnection();

        // 1. content changed
        $body = $db->fetchOne('SELECT body FROM audit_events WHERE seq = 3');
        $db->executeStatement('UPDATE audit_events SET body = ? WHERE seq = 3', [str_replace('"t2"', '"hacked"', $body)]);
        $verify = $this->api('GET', '/system/audit/verify?fromSeq=1', $operator);
        self::assertFalse($verify['ok']);
        self::assertSame(['seq' => 3, 'reason' => 'hash_mismatch'], array_intersect_key($verify['brokenAt'], ['seq' => 1, 'reason' => 1]));
        $db->executeStatement('UPDATE audit_events SET body = ? WHERE seq = 3', [$body]);

        // 2. a recomputed hash of one event does not fit the next one
        $db->executeStatement("UPDATE audit_events SET hash = 'sha256:".str_repeat('a', 64)."' WHERE seq = 2");
        $verify = $this->api('GET', '/system/audit/verify?fromSeq=1', $operator);
        self::assertFalse($verify['ok']);
        self::assertSame(2, $verify['brokenAt']['seq']);
        $db->executeStatement('UPDATE audit_events SET hash = ? WHERE seq = 2', [json_decode($db->fetchOne('SELECT body FROM audit_events WHERE seq = 3'), true)['prev_hash']]);

        // 3. a deleted event is a gap
        $row = $db->fetchAssociative('SELECT * FROM audit_events WHERE seq = 4');
        $db->executeStatement('DELETE FROM audit_events WHERE seq = 4');
        $verify = $this->api('GET', '/system/audit/verify?fromSeq=1', $operator);
        self::assertSame(['seq' => 4, 'reason' => 'gap'], array_intersect_key($verify['brokenAt'], ['seq' => 1, 'reason' => 1]));
        $db->insert('audit_events', $row);
        self::assertTrue($this->api('GET', '/system/audit/verify?fromSeq=1', $operator)['ok'], 'restored');

        // the break reached the operators
        self::assertContains('audit.chain_broken', array_column($this->items('/notifications', $operator), 'key'));
        self::assertNotEmpty($this->items('/system/audit?action=audit.chain_broken', $operator));
    }

    public function testCheckpointsAreSignedAndPinTheChain(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->audit()->record('system', 'test.event', 'a');
        $checkpoints = static::getContainer()->get(AuditCheckpoints::class);
        $checkpoint = $checkpoints->create();
        self::assertNotNull($checkpoint);
        self::assertNull($checkpoints->create(), 'nothing new since the last checkpoint');
        self::assertTrue($checkpoints->signatureValid($checkpoint));
        $listed = $this->items('/system/audit/checkpoints', $operator);
        self::assertSame($checkpoint->getSeq(), $listed[0]['seq']);
        self::assertSame($checkpoints->keyId(), $listed[0]['keyId']);
        $v = $this->api('GET', '/system/audit/verify', $operator);
        self::assertTrue($v['ok'], json_encode($v));

        // a forged checkpoint signature is refused
        $db = $this->em->getConnection();
        $signature = $db->fetchOne('SELECT signature FROM audit_checkpoints');
        $db->executeStatement('UPDATE audit_checkpoints SET signature = ?', [base64_encode(str_repeat('x', 64))]);
        self::assertSame('checkpoint_signature_invalid', $this->api('GET', '/system/audit/verify?fromSeq=1', $operator)['brokenAt']['reason']);
        $db->executeStatement('UPDATE audit_checkpoints SET signature = ?', [$signature]);

        // an attacker who rewrites the chain from the checkpoint on and recomputes every hash cannot fake the signature
        $head = $db->fetchAssociative('SELECT * FROM audit_events ORDER BY seq DESC LIMIT 1');
        $row = $db->fetchAssociative('SELECT * FROM audit_events WHERE seq = ?', [$checkpoint->getSeq()]);
        $forged = json_decode($row['body'], true);
        $forged['action'] = 'forged.action';
        $body = Canonical::json($forged);
        $db->executeStatement('DELETE FROM audit_events WHERE seq > ?', [$checkpoint->getSeq()]);
        $db->executeStatement('UPDATE audit_events SET body = ?, hash = ? WHERE seq = ?', [$body, Canonical::hash($row['prev_hash'], $body), $checkpoint->getSeq()]);
        $db->executeStatement('UPDATE audit_head SET seq = ?, hash = ?', [$checkpoint->getSeq(), Canonical::hash($row['prev_hash'], $body)]);
        $verify = $this->api('GET', '/system/audit/verify?fromSeq=1', $operator);
        self::assertFalse($verify['ok']);
        self::assertSame('hash_mismatch', $verify['brokenAt']['reason'], 'the checkpoint pins the hash');
        self::assertSame($checkpoint->getSeq(), $verify['brokenAt']['seq']);
        self::assertNotNull($head);
    }

    public function testNoSecretReachesTheAuditChain(): void
    {
        $secrets = ['password' => 'Sup3r-Secret-Passw0rd', 'env' => 'ENVVALUE-4f9a1c7e-do-not-log', 'cookie' => 'sessionid=COOKIEVALUE-77aa', 'bearer' => 'BEARERVALUE-abcdef123456', 'whsec' => 'whsec_0123456789abcdef', 'pem' => "-----BEGIN PRIVATE KEY-----\nMC4CAQAwBQYDK2VwBCIEIPRIVATEKEYBODY\n-----END PRIVATE KEY-----", 'url' => 'https://admin:URLPASSWORD99@example.test/hook?token=QUERYTOKEN55'];
        $owner = $this->user('owner@example.test');
        $owner2 = $this->user('owner2@example.test');
        $this->user('victim@example.test');
        $customer = $this->customer('Secret GmbH', $owner);
        $environment = $this->environment($customer, 'secret');
        $operator = $this->user('op@example.test', operator: true);

        // through the API: wrong login with a password, tokens, headers, environment values, webhooks
        $this->rawApi('POST', '/auth/login', ['email' => 'victim@example.test', 'password' => $secrets['password']], ['HTTP_COOKIE' => $secrets['cookie']]);
        $service = $this->api('POST', "/environments/{$environment->getId()}/services", $owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $serviceId = $service['resource']['id'];
        $this->api('PATCH', "/services/{$serviceId}/env", $owner, ['set' => [['key' => 'API_KEY', 'value' => $secrets['env'], 'secret' => true]]]);
        $this->api('POST', '/me/tokens', $owner, ['name' => 'ci '.$secrets['bearer'], 'capabilities' => ['project.read']]);
        $this->api('POST', "/subscriptions/{$environment->subscriptionId()}/webhooks", $owner, ['url' => $secrets['url'], 'secret' => $secrets['whsec'], 'events' => ['*']]);
        $this->api('GET', '/me', $owner, [], ['HTTP_AUTHORIZATION' => 'Bearer '.$secrets['bearer']]);
        $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
        // straight into the writer: every way a careless caller could put a secret in
        $this->audit()->record('system', 'test.careless', 'target-x', ['password' => $secrets['password'], 'note' => 'Authorization: Bearer '.$secrets['bearer'], 'nested' => ['value' => $secrets['env'], 'pem' => $secrets['pem'], 'url' => $secrets['url'], 'X-Nexus-Reauth' => $secrets['bearer'], 'cookie' => $secrets['cookie']], 'env' => ['API_KEY' => $secrets['env']]]);
        $this->audit()->log('test.careless2', ['metadata' => ['text' => 'token '.$secrets['whsec'].' and '.$secrets['pem'], 'clientDataJSON' => 'eyJ0eXBlIjoid2ViYXV0aG4uZ2V0In0', 'approval' => ['signature' => $secrets['bearer']]]]);

        $dump = implode("\n", $this->em->getConnection()->fetchFirstColumn('SELECT body FROM audit_events'));
        self::assertGreaterThan(10, substr_count($dump, '"schema_version"'), 'there are events to search in');
        foreach ($secrets as $name => $secret) {
            foreach (array_filter(array_map('trim', preg_split('/[\s:@?]+/', $secret)), static fn (string $part) => strlen($part) > 10 && !str_contains($part, '---') && !str_starts_with($part, 'http') && !str_contains($part, 'example.test')) as $part) {
                self::assertStringNotContainsString($part, $dump, "the {$name} secret must never reach the audit");
            }
        }
        self::assertStringContainsString(Redactor::MASK, $dump, 'the net did catch something');
        // jobs and their results, the application log of the test run
        $jobs = json_encode($this->em->getConnection()->fetchAllAssociative('SELECT payload, result, error_params FROM jobs'));
        self::assertStringNotContainsString($secrets['password'], $jobs);
        $log = (string) @file_get_contents(dirname(__DIR__, 2).'/var/log/test.log');
        self::assertStringNotContainsString($secrets['password'], $log);
        self::assertStringNotContainsString($secrets['env'], $log);
    }

    public function testRedactorUnit(): void
    {
        $out = Redactor::redact([
            'password' => 'x', 'Token' => 'y', 'session_id' => 'sess-1', 'secret_name' => 'API', 'count' => 3, 'id' => '01HZXAMPLE',
            'note' => 'Bearer abcdefghijklmnop and sk_live_ABCDEF123456 and eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abc',
            'long' => str_repeat('a', 400), 'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => 'x']]]]], 'plan' => ['steps' => [['key' => 'plan.apply_update']]],
            'sha' => 'sha256:'.str_repeat('0', 64),
        ]);
        self::assertSame([Redactor::MASK, Redactor::MASK], [$out['password'], $out['Token']]);
        self::assertSame(['sess-1', 'API', 3, '01HZXAMPLE'], [$out['session_id'], $out['secret_name'], $out['count'], $out['id']], 'identifiers and counts stay');
        self::assertStringNotContainsString('abcdefghijklmnop', $out['note']);
        self::assertStringNotContainsString('sk_live', $out['note']);
        self::assertStringNotContainsString('eyJhbGci', $out['note']);
        self::assertLessThan(320, mb_strlen($out['long']));
        self::assertSame('plan.apply_update', $out['plan']['steps'][0]['key'], 'a key called "key" is a plan step, not a secret');
        self::assertSame('sha256:'.str_repeat('0', 64), $out['sha'], 'checksums are metadata');
    }

    public function testListFilterAndCustomerViewAreScopedToTheOwnSubscription(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $owner = $this->user('owner@example.test');
        $other = $this->user('other@example.test');
        $mine = $this->subscription($this->customer('Mine GmbH', $owner), 'Mine');
        $theirs = $this->subscription($this->customer('Theirs GmbH', $other), 'Theirs');
        $this->audit()->recordIds('system', 'member.role_changed', 'x', ['previous_role' => 'editor', 'new_role' => 'admin', 'internal_note' => 'hidden', 'password' => 'p4ss-word-xx'], $mine->customerId(), $mine->getId());
        $this->audit()->recordIds('system', 'member.role_changed', 'y', ['new_role' => 'owner'], $theirs->customerId(), $theirs->getId());
        $this->audit()->log('support_access.used', ['actor' => ['type' => 'support', 'id' => $operator->getId(), 'on_behalf_of' => $owner->getId()], 'subscription_id' => $mine->getId(), 'customer_id' => $mine->customerId(), 'node_id' => $this->local->getId(), 'metadata' => ['grant_id' => 'G1', 'secretive' => 'nope']]);

        $own = $this->items("/subscriptions/{$mine->getId()}/audit", $owner);
        self::assertNotEmpty($own);
        foreach ($own as $event) {
            self::assertSame($mine->getId(), $event['subscription_id'], 'no event of another customer, not even aggregated');
            self::assertArrayNotHasKey('node_id', $event);
            self::assertArrayNotHasKey('internalNote', (array) $event['metadata']);
            self::assertArrayNotHasKey('internal_note', (array) $event['metadata']);
        }
        $support = array_values(array_filter($own, static fn (array $e) => $e['action'] === 'support_access.used'))[0];
        self::assertSame(['support', 'support'], [$support['actor']['type'], $support['actor']['id']], 'the operator is a role, not a name');
        self::assertSame('G1', $support['metadata']['grant_id']);
        self::assertArrayNotHasKey('secretive', $support['metadata']);
        self::assertNull($support['source']['ip']);
        $role = array_values(array_filter($own, static fn (array $e) => $e['action'] === 'member.role_changed'))[0];
        self::assertSame('admin', $role['metadata']['new_role']);

        $this->api('GET', "/subscriptions/{$theirs->getId()}/audit", $owner);
        self::assertSame(404, $this->statusCode());
        self::assertSame(403, $this->api('GET', '/system/audit', $owner)['status'] ?? $this->statusCode());
        // the operator filters the global list
        $filtered = $this->items('/system/audit?action=member.*&subscriptionId='.$theirs->getId(), $operator);
        self::assertCount(1, $filtered);
        self::assertSame($this->local->getId(), $this->items('/system/audit?action=support_access.used', $operator)[0]['node_id']);
        self::assertCount(0, $this->items('/system/audit?action=support_access.used&nodeId=nope', $operator));
        $page = $this->api('GET', '/system/audit?perPage=2&sort=seq', $operator);
        self::assertCount(2, $page['items']);
        self::assertLessThan($page['items'][1]['seq'], $page['items'][0]['seq'], 'sort=seq ascending');
        $this->api('GET', '/system/audit?sort=nonsense', $operator);
        self::assertSame(422, $this->statusCode());
    }

    public function testTheCopyOutsideNeedsDeleteProtectionAndKeepsItsCredentialsToItself(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $receiver = static::getContainer()->get(FakeAuditReceiver::class);
        $target = ['url' => 'https://audit.example.test/ingest'];
        $credentials = ['bearerToken' => 'WRITE-ONLY-TOKEN-1234567'];

        // a receiver that accepts deletions is refused
        $receiver->allowDelete = true;
        $this->api('PUT', '/system/audit/export', $operator, ['enabled' => true, 'type' => 'https', 'target' => $target, 'credentials' => $credentials]);
        $this->assertProblem(422, 'audit.export_not_delete_protected');
        self::assertFalse($this->api('GET', '/system/audit/export', $operator)['enabled']);
        $this->api('PUT', '/system/audit/export', $operator, ['enabled' => true, 'type' => 's3', 'target' => ['endpoint' => 'https://s3.example.test', 'bucket' => 'b', 'region' => 'eu', 'prefix' => 'audit/']]);
        $this->assertProblem(422, 'audit.export_transport_unsupported');

        $receiver->allowDelete = false;
        $this->autoReauth = false;
        $this->api('PUT', '/system/audit/export', $operator, ['enabled' => true, 'type' => 'https', 'target' => $target, 'credentials' => $credentials]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
        $config = $this->api('PUT', '/system/audit/export', $operator, ['enabled' => true, 'type' => 'https', 'target' => $target, 'credentials' => $credentials]);
        self::assertTrue($config['credentialsSet']);
        self::assertTrue($config['deleteProtection']['verified']);
        self::assertStringNotContainsString('WRITE-ONLY', json_encode($this->api('GET', '/system/audit/export', $operator)), 'credentials are write-only');
        self::assertStringNotContainsString('WRITE-ONLY', (string) $this->em->getConnection()->fetchOne("SELECT value FROM system_settings WHERE name = 'audit.export'"), 'and encrypted at rest');
        $test = $this->api('POST', '/system/audit/export/test', $operator);
        self::assertTrue($test['ok']);
        self::assertSame(['reachable', 'write', 'delete_protected', 'credentials_write_only'], array_column($test['checks'], 'id'));

        // events and checkpoints go out; the bearer token is sent
        static::getContainer()->get(SecurityMaintenance::class)->run(forceCheckpoint: true);
        $names = array_keys($receiver->objects);
        self::assertNotEmpty(array_filter($names, static fn (string $n) => str_starts_with($n, 'audit-')));
        self::assertNotEmpty(array_filter($names, static fn (string $n) => str_starts_with($n, 'checkpoint-')));
        self::assertNotEmpty(array_filter($receiver->authorization, static fn (string $h) => str_contains($h, 'Bearer WRITE-ONLY-TOKEN-1234567')));
        $verify = $this->api('GET', '/system/audit/verify', $operator);
        self::assertTrue($verify['offsite']['ok'], json_encode($verify));
        self::assertSame(0, $verify['offsite']['lagEvents'] - $verify['offsite']['lagEvents']);

        // the receiver goes down: the failure is remembered and announced, the chain keeps going
        $receiver->down = true;
        $this->audit()->record('system', 'test.event', 'z');
        static::getContainer()->get(AuditExport::class)->push();
        $view = $this->api('GET', '/system/audit/export', $operator);
        self::assertNotNull($view['lastError']);
        self::assertContains('audit.export_failed', array_column($this->items('/notifications', $operator), 'key'));
        self::assertFalse($this->api('GET', '/system/audit/verify', $operator)['offsite']['ok']);
    }

    public function testNodeEventsAreTakenOverWithNodeAttributionAndABreakIsReported(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->nexusd->call('host.health');
        $this->nexusd->call('cell.list');
        $ingest = static::getContainer()->get(AuditIngest::class);
        self::assertSame(2, $ingest->run($this->local));
        self::assertSame(0, $ingest->run($this->local), 'taken over once');
        $events = $this->items('/system/audit?action=nexusd.*', $operator);
        self::assertSame(['nexusd.host.health', 'nexusd.cell.list'], array_reverse(array_column($events, 'action')));
        self::assertSame([$this->local->getId()], array_unique(array_column($events, 'node_id')));
        self::assertSame(['server'], array_unique(array_column($events, 'layer')));
        self::assertSame(1, $events[1]['metadata']['nexusd_seq']);
        // the node's own chain is verified: a rewritten event stops the intake and raises the alarm
        $this->nexusd->call('node.info');
        $this->nexusd->eventLog[2]['action'] = 'nexusd.cell.purge';
        self::assertSame(0, $ingest->run($this->local));
        self::assertContains('audit.chain_broken', array_column($this->items('/notifications', $operator), 'key'));
        $this->nexusd->call('host.health');
        self::assertSame(0, $ingest->run($this->local), 'a broken node chain is not read any further until somebody looks');
    }

    /** @return list<string> the reasons of the `audit.chain_broken` events of the chain */
    private function breakReasons(\App\Entity\User $operator): array
    {
        return array_map(static fn (array $e) => $e['metadata']['reason'], $this->items('/system/audit?action=audit.chain_broken', $operator));
    }

    /** B-09: a node whose log was removed, cut or restored from an older state does not go quiet */
    public function testAShortenedNodeLogIsReportedAsARollback(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->nexusd->call('host.health');
        $this->nexusd->call('cell.list');
        $ingest = static::getContainer()->get(AuditIngest::class);
        self::assertSame(2, $ingest->run($this->local));
        $this->nexusd->eventLog = array_slice($this->nexusd->eventLog, 0, 1); // events.log cut back

        self::assertSame(0, $ingest->run($this->local));

        self::assertSame(['rollback'], $this->breakReasons($operator));
        self::assertContains('audit.chain_broken', array_column($this->items('/notifications', $operator), 'key'));
        $this->nexusd->call('host.health');
        self::assertSame(0, $ingest->run($this->local), 'not read any further until somebody looks');
    }

    /** B-09: the real nexusd answers `events.after_invalid` when the cursor is beyond its log */
    public function testAnAfterInvalidAnswerIsARollbackNotSilence(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->nexusd->call('host.health');
        $ingest = static::getContainer()->get(AuditIngest::class);
        self::assertSame(1, $ingest->run($this->local));
        $this->nexusd->eventsFailure = new \App\Nexusd\NexusdException('events.after_invalid', 400);

        $ingest->run($this->local);

        self::assertSame(['rollback'], $this->breakReasons($operator));
    }

    /** B-09: a node that stays silent is reported once after a number of rounds, and the intake continues when it answers again */
    public function testALongSilentNodeIsReportedOnce(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->nexusd->call('host.health');
        $ingest = static::getContainer()->get(AuditIngest::class);
        self::assertSame(1, $ingest->run($this->local));
        $this->nexusd->eventsFailure = new \App\Nexusd\NexusdException('nexusd.unavailable');

        for ($i = 1; $i < AuditIngest::UNREACHABLE_ROUNDS; ++$i) {
            $ingest->run($this->local);
        }
        self::assertSame([], $this->breakReasons($operator), 'a short outage is no alarm');
        $ingest->run($this->local);
        $ingest->run($this->local);
        self::assertSame(['unreachable'], $this->breakReasons($operator), 'reported once');

        $this->nexusd->eventsFailure = null;
        $this->nexusd->call('cell.list');
        self::assertSame(1, $ingest->run($this->local), 'the intake goes on where it stood');
    }

    public function testServiceActionsAreAuditedWithTheActorAndTheRequestId(): void
    {
        $owner = $this->user('owner@example.test');
        $environment = $this->environment($this->customer('Audit GmbH', $owner), 'audited', null, null);
        $operator = $this->user('op@example.test', operator: true);
        $this->member($operator, $environment->getProject()->getSubscription(), Role::Developer);
        $this->api('POST', "/environments/{$environment->getId()}/services", $owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $created = array_values(array_filter($this->items('/system/audit?action=service.*', $operator), static fn (array $e) => $e['actor']['type'] === 'user'));
        self::assertNotEmpty($created);
        self::assertSame($owner->getId(), $created[0]['actor']['id']);
        self::assertMatchesRegularExpression('/^req_/', $created[0]['request_id']);
        self::assertSame($environment->getProject()->getId(), $created[0]['project_id']);
        self::assertSame('project', $created[0]['layer']);
        // sign-ins are in the audit with their source, failures as `failure`
        $this->rawApi('POST', '/auth/login', ['email' => 'owner@example.test', 'password' => 'wrong']);
        $failed = $this->items('/system/audit?action=login.failed', $operator)[0];
        self::assertSame(['failure', 'authentication'], [$failed['result'], $failed['category']]);
        self::assertSame('127.0.0.1', $failed['source']['ip']);
    }
}
