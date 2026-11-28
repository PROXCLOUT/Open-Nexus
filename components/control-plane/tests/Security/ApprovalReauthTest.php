<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Environment;
use App\Entity\User;
use App\Tests\ApiTestCase;

/**
 * "One prompt instead of two" and "one signature for several cells" (ADR-0017 addendum 2026-11-28):
 * the passkey signature of the second-signature step is the fresh proof of the person for operations with `x-approval`,
 * and one batch challenge covers all cells of a server.
 */
final class ApprovalReauthTest extends ApiTestCase
{
    private User $owner;
    private User $admin;
    private Environment $production;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->admin = $this->user('admin@example.test', operator: true);
        $this->production = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxProjects' => 3, 'maxEnvironmentsPerProject' => 3, 'maxServices' => 5, 'maxDatabases' => 2]));
        $this->authenticator($this->admin); // registering a passkey is a change of consequence: with the automatic re-authentication
        $this->autoReauth = false; // the point of these tests: no `X-Nexus-Reauth`
        $this->token = $this->login($this->admin);
    }

    /** @return array<string, mixed> */
    private function staging(): array
    {
        $project = $this->production->getProject();
        $job = $this->api('POST', "/projects/{$project->getId()}/environments", $this->owner, ['name' => 'Staging', 'kind' => 'staging', 'confirm' => true], ['HTTP_X_NEXUS_REAUTH' => $this->reauthHeader($this->login($this->owner))['HTTP_X_NEXUS_REAUTH']]);
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $this->api('GET', '/environments/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, mixed> the challenge in this session; `$fresh`: asked with a valid `X-Nexus-Reauth`, like the panel does after a re-authentication */
    private function challenge(string $token, string $op, array $targets, bool $fresh = false): array
    {
        $body = count($targets) > 1 ? ['op' => $op, 'targets' => $targets] : ['op' => $op, 'target' => $targets[0]];

        return $this->apiWithToken('POST', '/auth/approval-challenge', $token, $body, $fresh ? $this->reauthHeader($token) : []);
    }

    private function sign(array $challenge, array $override = []): array
    {
        return ['optionsId' => $challenge['optionsId'], 'credential' => $this->authenticator($this->admin)->assertion($challenge['publicKey']['challenge'], $override)];
    }

    private function env(string $id): array
    {
        return ['type' => 'environment', 'id' => $id];
    }

    public function testThePlanNeedsNoReauthForSomeoneWhoCanSignButStillForOthers(): void
    {
        $staging = $this->staging();
        $path = "/environments/{$staging['id']}/purge-now";
        $this->apiWithToken('POST', $path, $this->token, ['reason' => 'Vertrag beendet']);
        self::assertSame(200, $this->statusCode(), 'plan: nothing changes, the signature comes with the confirmation');

        // an operator without a passkey keeps the re-authentication, also for the plan
        $other = $this->user('admin2@example.test', operator: true);
        $this->apiWithToken('POST', $path, $this->login($other), ['reason' => 'Vertrag beendet']);
        $this->assertProblem(403, 'auth.reauth_required');
    }

    public function testTheSignatureStandsInForTheReauthOfTheConfirmation(): void
    {
        $staging = $this->staging();
        $path = "/environments/{$staging['id']}/purge-now";
        $body = ['reason' => 'Vertrag beendet', 'confirmName' => $staging['name'], 'confirm' => true];

        // neither token nor signature
        $this->apiWithToken('POST', $path, $this->token, $body);
        $this->assertProblem(403, 'auth.reauth_required');

        // one passkey signature: no separate re-authentication needed
        $signed = $this->sign($this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id'])]));
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => $signed]);
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertArrayNotHasKey($staging['cellId'], $this->nexusd->cells);
    }

    public function testASignatureThatIsNotValidForThisSessionOrPersonDoesNotCount(): void
    {
        $env = $this->production;
        $path = "/environments/{$env->getId()}/purge-now";
        $body = ['reason' => 'Vertrag beendet', 'confirmName' => $env->getName(), 'confirm' => true];
        $target = $this->env($env->getId());

        // challenge made in another session
        $foreign = $this->sign($this->challenge($this->login($this->admin), 'cell.purge_now', [$target]));
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => $foreign]);
        $this->assertProblem(403, 'auth.reauth_required');

        // wrong signature (stale counter / foreign key)
        $bad = $this->sign($this->challenge($this->token, 'cell.purge_now', [$target]), ['rpId' => 'evil.example.test']);
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => $bad]);
        $this->assertProblem(403, 'auth.reauth_required');

        // no user verification
        $noUv = $this->sign($this->challenge($this->token, 'cell.purge_now', [$target]), ['flags' => 0x01]);
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => $noUv]);
        $this->assertProblem(403, 'auth.reauth_required');

        // the signature of another person
        $other = $this->user('admin3@example.test', operator: true);
        $this->autoReauth = true;
        $this->authenticator($other);
        $this->autoReauth = false;
        $mine = $this->challenge($this->token, 'cell.purge_now', [$target]);
        $theirs = ['optionsId' => $mine['optionsId'], 'credential' => $this->authenticator($other)->assertion($mine['publicKey']['challenge'])];
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => $theirs]);
        $this->assertProblem(403, 'auth.reauth_required');
    }

    /**
     * An envelope of nexusd's approval page (dedicated approver passkey) cannot be verified by the control plane. It stands in for the re-authentication
     * only when its challenge was asked with a fresh `X-Nexus-Reauth`: the person proved who they are when the signing began (checkpoint 2, ST-02).
     */
    public function testAnEnvelopeOfTheApprovalPageStandsInForTheReauthOnlyForAChallengeAskedWithOne(): void
    {
        $staging = $this->staging();
        $path = "/environments/{$staging['id']}/purge-now";
        $body = ['reason' => 'Vertrag beendet', 'confirmName' => $staging['name'], 'confirm' => true];
        $stale = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id'])]);
        $forged = ['type' => 'webauthn', 'credentialId' => 'approver-cred', 'clientDataJSON' => 'Y2Q', 'authenticatorData' => 'YWQ', 'signature' => 'c2ln', 'nonce' => $stale['nonce'], 'notAfter' => $stale['expiresAt']];
        // a session alone (a stolen token) gets a challenge and can write an envelope around its nonce: that is no proof of the person
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => ['optionsId' => $stale['optionsId'], 'envelope' => $forged]]);
        $this->assertProblem(403, 'auth.reauth_required');
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells, 'nothing was stopped or deleted');
        self::assertSame('active', $this->api('GET', '/environments/'.$staging['id'], $this->owner)['status']);

        $challenge = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id'])], true);
        $envelope = ['type' => 'webauthn', 'credentialId' => 'approver-cred', 'clientDataJSON' => 'Y2Q', 'authenticatorData' => 'YWQ', 'signature' => 'c2ln', 'nonce' => $challenge['nonce'], 'notAfter' => $challenge['expiresAt']];

        // wrong nonce, incomplete, someone else's challenge: still the normal re-authentication
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => ['optionsId' => $challenge['optionsId'], 'envelope' => ['nonce' => 'AAAAAAAAAAAAAAAAAAAAAAAA'] + $envelope]]);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => ['optionsId' => $challenge['optionsId'], 'envelope' => array_diff_key($envelope, ['signature' => 1])]]);
        $this->assertProblem(403, 'auth.reauth_required');
        $foreign = $this->challenge($this->login($this->admin), 'cell.purge_now', [$this->env($staging['id'])]);
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => ['optionsId' => $foreign['optionsId'], 'envelope' => ['nonce' => $foreign['nonce']] + $envelope]]);
        $this->assertProblem(403, 'auth.reauth_required');

        // the envelope for this very challenge: no password/passkey re-authentication on top
        $this->apiWithToken('POST', $path, $this->token, $body + ['approval' => ['optionsId' => $challenge['optionsId'], 'envelope' => $envelope]]);
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertArrayNotHasKey($staging['cellId'], $this->nexusd->cells);
    }

    public function testABatchEnvelopeOfTheApprovalPageStandsInForTheReauth(): void
    {
        $staging = $this->staging();
        $project = $this->production->getProject();
        $path = "/projects/{$project->getId()}/purge-now";
        $body = ['reason' => 'Kunde ausgezogen', 'confirmName' => $project->getName(), 'confirm' => true];
        $stale = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id']), $this->env($this->production->getId())]);
        $this->apiWithToken('POST', $path, $this->token, $body + ['approvals' => [['optionsId' => $stale['optionsId'], 'envelope' => ['type' => 'webauthn', 'credentialId' => 'x', 'clientDataJSON' => 'x', 'authenticatorData' => 'x', 'signature' => 'x', 'nonce' => $stale['nonce'], 'notAfter' => $stale['expiresAt'], 'targets' => $stale['targets']]]]]);
        $this->assertProblem(403, 'auth.reauth_required');
        $challenge = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id']), $this->env($this->production->getId())], true);
        $envelope = ['type' => 'webauthn', 'credentialId' => 'approver-cred', 'clientDataJSON' => 'Y2Q', 'authenticatorData' => 'YWQ', 'signature' => 'c2ln', 'nonce' => $challenge['nonce'], 'notAfter' => $challenge['expiresAt']];

        // an envelope that names other cells than the challenge does not count
        $this->apiWithToken('POST', $path, $this->token, $body + ['approvals' => [['optionsId' => $challenge['optionsId'], 'envelope' => $envelope + ['targets' => ['c-other']]]]]);
        $this->assertProblem(403, 'auth.reauth_required');

        $this->apiWithToken('POST', $path, $this->token, $body + ['approvals' => [['optionsId' => $challenge['optionsId'], 'envelope' => $envelope + ['targets' => $challenge['targets']]]]]);
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
    }

    /**
     * Checkpoint 2, ST-02: where an operation with a second signature reaches no cell, nexusd never sees the envelope. A forged one must not be the only
     * thing between a stolen session and the deletion: a subscription without projects, a backup without a snapshot on the node.
     */
    public function testAForgedEnvelopeNeverReplacesTheReauthWhereNoCellChecksIt(): void
    {
        $empty = $this->subscription($this->managed($this->production->getProject()->getSubscription()->getCustomer()), 'Leer');
        $any = $this->challenge($this->token, 'cell.purge_now', [$this->env($this->production->getId())]); // any challenge of this session will do for the attacker
        $forged = ['optionsId' => $any['optionsId'], 'envelope' => ['type' => 'webauthn', 'credentialId' => 'x', 'clientDataJSON' => 'x', 'authenticatorData' => 'x', 'signature' => 'x', 'nonce' => $any['nonce'], 'notAfter' => $any['expiresAt']]];

        $this->apiWithToken('POST', "/subscriptions/{$empty->getId()}/purge-now", $this->token, ['reason' => 'aufgeräumt', 'confirmName' => 'Leer', 'confirm' => true, 'approval' => $forged]);
        $this->assertProblem(403, 'auth.reauth_required');
        self::assertSame('active', $this->api('GET', '/subscriptions/'.$empty->getId(), $this->owner)['status']);

        $backup = new \App\Entity\Backup($this->managed($this->production), 'alt', 'manual');
        $this->em->persist($backup);
        $this->em->flush();
        $this->apiWithToken('DELETE', '/backups/'.$backup->getId(), $this->token, ['reason' => 'aufgeräumt', 'confirm' => true, 'approval' => $forged]);
        $this->assertProblem(403, 'auth.reauth_required');

        // the deletion policy "passkey" is not met by an envelope either: its method is the one of the re-authentication that was verified here (a password)
        $this->autoReauth = true;
        $this->api('PATCH', '/system/settings/deletion', $this->admin, ['version' => $this->api('GET', '/system/settings/deletion', $this->admin)['version'], 'changes' => ['confirmMethod' => 'passkey']]);
        self::assertSame(200, $this->statusCode(), json_encode($this->lastProblem()));
        $this->autoReauth = false;
        $fresh = $this->challenge($this->token, 'cell.purge_now', [$this->env($this->production->getId())], true);
        $this->apiWithToken('POST', "/subscriptions/{$empty->getId()}/purge-now", $this->token, ['reason' => 'aufgeräumt', 'confirmName' => 'Leer', 'confirm' => true, 'approval' => ['optionsId' => $fresh['optionsId'], 'envelope' => ['nonce' => $fresh['nonce'], 'notAfter' => $fresh['expiresAt']] + $forged['envelope']]]);
        $this->assertProblem(403, 'auth.passkey_required');
    }

    public function testOperationsWithoutASecondSignatureKeepTheReauth(): void
    {
        $env = $this->production;
        $signed = $this->sign($this->challenge($this->token, 'cell.purge_now', [$this->env($env->getId())]));
        $this->apiWithToken('POST', '/me/tokens', $this->token, ['name' => 'ci', 'capabilities' => ['project.read'], 'approval' => $signed]);
        $this->assertProblem(403, 'auth.reauth_required');
    }

    public function testOneBatchSignatureCoversAllCellsOfAProject(): void
    {
        $staging = $this->staging();
        $project = $this->production->getProject();
        $path = "/projects/{$project->getId()}/purge-now";
        $body = ['reason' => 'Kunde ausgezogen', 'confirmName' => $project->getName(), 'confirm' => true];

        $challenge = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id']), $this->env($this->production->getId())]);
        $cells = [$staging['cellId'], $this->production->cellId()];
        sort($cells, SORT_STRING);
        self::assertSame($cells, $challenge['targets']);
        $nodeId = $this->nexusd->call('node.info')['nodeId'];
        self::assertSame(\App\Auth\Approvals::digest('cell.purge_now', $nodeId, 'batch:'.implode(',', $cells), $challenge['nonce'], $challenge['expiresAt']), $challenge['digest']);
        self::assertNull($challenge['approvalUrl']);

        $job = $this->apiWithToken('POST', $path, $this->token, $body + ['approvals' => [$this->sign($challenge)]]);
        self::assertSame([202, 'succeeded'], [$this->statusCode(), $job['status']], json_encode($job));
        self::assertSame([], $this->nexusd->cells);
        // every cell got the same envelope with the whole list
        $sent = array_filter($this->nexusd->calls ?? [], static fn ($c) => ($c['op'] ?? '') === 'cell.purge_now');
        foreach ($sent as $call) {
            self::assertSame($cells, $call['approval']['targets'] ?? null);
        }
    }

    public function testABatchSignatureDoesNotCoverACellOutsideItNorAnotherOperation(): void
    {
        $staging = $this->staging();
        $project = $this->production->getProject();
        $path = "/projects/{$project->getId()}/purge-now";
        $body = ['reason' => 'Kunde ausgezogen', 'confirmName' => $project->getName(), 'confirm' => true];

        // signed for staging + production, but a third cell (the project got another environment meanwhile) is not covered
        $partial = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id']), $this->env($this->production->getId())]);
        $third = $this->api('POST', "/projects/{$project->getId()}/environments", $this->owner, ['name' => 'Preview', 'kind' => 'preview', 'confirm' => true], $this->reauthHeader($this->login($this->owner)));
        if ($this->statusCode() === 202) {
            $this->apiWithToken('POST', $path, $this->token, $body + ['approvals' => [$this->sign($partial)]]);
            $this->assertProblem(403, 'approval.required');
        }

        // the batch is not accepted as the signature of the normal purge
        $other = $this->challenge($this->token, 'cell.purge_now', [$this->env($staging['id']), $this->env($this->production->getId())]);
        $this->apiWithToken('POST', "/environments/{$staging['id']}/purge-now", $this->token, $body + ['confirmName' => $staging['name'], 'approval' => $this->sign($other)]);
        self::assertGreaterThanOrEqual(403, $this->statusCode());
        self::assertArrayHasKey($staging['cellId'], $this->nexusd->cells);
    }

    public function testBatchChallengeNeedsOneNodeAndAPasskeyAndNoApprovalPage(): void
    {
        $staging = $this->staging();
        $targets = [$this->env($staging['id']), $this->env($this->production->getId())];

        // not supported for operations that are not about cells
        $this->apiWithToken('POST', '/auth/approval-challenge', $this->token, ['op' => 'snapshot.delete', 'targets' => $targets]);
        $this->assertProblem(422, 'approval.batch_unsupported');
        // only environments
        $this->apiWithToken('POST', '/auth/approval-challenge', $this->token, ['op' => 'cell.purge_now', 'targets' => [['type' => 'project', 'id' => $this->production->getProject()->getId()], $targets[0]]]);
        $this->assertProblem(422, 'approval.target_invalid');
        // a second node: one signature per server
        $worker = new \App\Entity\Node('worker', ['web'], 'http://10.77.0.2:7701', false, null, null, '10.77.0.2', 'online');
        $this->em->persist($worker);
        $this->em->flush();
        $remote = $this->environment($this->customer('B GmbH', $this->owner), 'b', node: $worker);
        $this->apiWithToken('POST', '/auth/approval-challenge', $this->token, ['op' => 'cell.purge_now', 'targets' => [$targets[0], $this->env($remote->getId())]]);
        $this->assertProblem(422, 'approval.batch_multi_node');
    }
}
