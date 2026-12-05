<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\AuditEvent;
use App\Entity\Environment;
use App\Entity\Event;
use App\Entity\User;
use App\Nexusd\NexusdException;
use App\Security\Capabilities;
use App\Security\OperatorRoles;
use App\Tests\ApiTestCase;

/**
 * Break-glass system terminal (ADR-0027): capability `system.shell` (Administrator only), fresh re-authentication, the second signature over
 * `host.shell.open`, reason and lifetime, audit and operator notification; and the operator's root shell INSIDE a cell (`asRoot`).
 */
final class SystemShellTest extends ApiTestCase
{
    private User $admin;
    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->admin = $this->user('admin@example.test', operator: true);
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo');
        \App\Tests\Support\FakeNexusd::$actorProbe = static fn (): string => static::getContainer()->get(\App\Nexusd\Actor::class)->current();
    }

    protected function tearDown(): void
    {
        \App\Tests\Support\FakeNexusd::$actorProbe = null;
        parent::tearDown();
    }

    private function path(): string
    {
        return '/system/nodes/'.$this->local->getId().'/shell-sessions';
    }

    /** @return array<string, mixed> */
    private function body(?User $signer = null, array $more = []): array
    {
        return $more + ['reason' => 'Plattenplatz prüfen und Dienst neu starten', 'durationMinutes' => 15]
            + ($signer === null ? [] : $this->approval($signer, 'host.shell.open', ['type' => 'node', 'id' => $this->local->getId()]));
    }

    /** @return list<string> */
    private function auditActions(): array
    {
        return array_map(static fn (AuditEvent $e) => $e->toArray()['action'] ?? '', $this->em->getRepository(AuditEvent::class)->findAll());
    }

    public function testTheCapabilityIsHeldByTheAdministratorOnlyAndNeverByTokensOrServiceAccounts(): void
    {
        self::assertTrue(Capabilities::exists('system.shell'));
        self::assertContains('system.shell', OperatorRoles::catalog());
        self::assertNull(OperatorRoles::builtinCapabilities('administrator'), 'the administrator holds every capability');
        foreach (['support', 'technician', 'readonly'] as $role) {
            self::assertNotContains('system.shell', OperatorRoles::builtinCapabilities($role), $role);
        }
        foreach (['support' => 'support', 'technician' => 'technician', 'readonly' => 'readonly'] as $who => $role) {
            $user = $this->user("$who@example.test", true, operatorRole: $role);
            $this->api('POST', $this->path(), $user, $this->body()); // it cannot even get a challenge: no capability
            self::assertSame(403, $this->statusCode(), $who);
            self::assertSame('system.shell', $this->lastProblem()['params']['capability'] ?? null, $who);
        }
        $this->api('POST', $this->path(), $this->owner, $this->body());
        self::assertSame(403, $this->statusCode(), 'customers never');
        self::assertSame([], $this->nexusd->callsOf('host.shell.open'));

        // a personal token of the administrator cannot hold it, whatever it asks for
        $token = $this->api('POST', '/me/tokens', $this->admin, ['name' => 'ci', 'capabilities' => ['system.read', 'system.shell']]);
        $raw = $token['token'] ?? '';
        $this->apiWithToken('POST', $this->path(), $raw, $this->body());
        self::assertSame(403, $this->statusCode());
        // and a service account may not even be created with it
        $this->api('POST', '/system/service-accounts', $this->admin, ['name' => 'Bot', 'capabilities' => ['project.read', 'system.shell'], 'scope' => ['level' => 'platform']]);
        self::assertSame(422, $this->statusCode());
        self::assertSame('serviceaccount.capability_not_allowed', $this->lastProblem()['code'] ?? null);
    }

    public function testASecondSignatureAndAFreshConfirmationAreBothRequired(): void
    {
        // no second signature: the control plane never opens a host shell alone
        $this->api('POST', $this->path(), $this->admin, $this->body());
        $this->assertProblem(403, 'approval.required');
        // the signature of another operation does not count
        $this->api('POST', $this->path(), $this->admin, ['reason' => 'Plattenplatz prüfen', 'durationMinutes' => 5] + $this->approval($this->admin, 'node.decommission', ['type' => 'node', 'id' => $this->local->getId()]));
        $this->assertProblem(403, 'approval.invalid'); // the challenge is bound to the operation
        self::assertSame([], $this->nexusd->callsOf('host.shell.open'));

        // the signature alone is no fresh confirmation (x-approval is NOT set: no "one prompt instead of two")
        $this->autoReauth = false;
        $this->api('POST', $this->path(), $this->admin, $this->body($this->admin));
        $this->assertProblem(403, 'auth.reauth_required');
        self::assertSame([], $this->nexusd->callsOf('host.shell.open'));
    }

    public function testOpeningRecordsAuditNotifiesOperatorsAndForwardsTheApprovalToNexusd(): void
    {
        $session = $this->api('POST', $this->path(), $this->admin, $this->body($this->admin, ['cols' => 100, 'rows' => 30]));
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertStringStartsWith('hs_', $session['id']);
        self::assertTrue($session['recording']);
        self::assertSame($this->local->getId(), $session['nodeId']);
        self::assertStringContainsString('/ws/terminal/', $session['wsUrl']);
        self::assertGreaterThan(time() + 14 * 60, strtotime($session['endsAt']));

        $call = $this->nexusd->callsOf('host.shell.open')[0];
        self::assertSame([900, 100, 30], [$call['ttlSeconds'], $call['cols'], $call['rows']]);
        self::assertSame('Plattenplatz prüfen und Dienst neu starten', $call['reason']);
        $approval = end($this->nexusd->approvals);
        self::assertSame($this->authenticator($this->admin)->credentialId, $approval['credentialId'], 'nexusd gets the signature and verifies it itself');

        self::assertContains('system.shell.opened', $this->auditActions());
        $events = array_values(array_filter($this->em->getRepository(Event::class)->findAll(), static fn (Event $e) => $e->getKey() === 'system_shell.opened'));
        self::assertCount(1, $events, 'all operators are told');
        self::assertSame(['operator'], $events[0]->getAudiences());
        self::assertSame('critical', $events[0]->getSeverity());
    }

    public function testValidationOfReasonAndDuration(): void
    {
        foreach ([['reason' => 'kurz'], ['durationMinutes' => 61], ['durationMinutes' => 0], ['reason' => "Wartung\nmit Zeilenumbruch"]] as $bad) {
            $this->api('POST', $this->path(), $this->admin, $this->body($this->admin, $bad));
            self::assertSame(422, $this->statusCode(), json_encode($bad));
        }
        self::assertSame([], $this->nexusd->callsOf('host.shell.open'));
    }

    public function testASwitchedOffOrBusyHostShellIsReportedAndAudited(): void
    {
        $this->nexusd->failures['host.shell.open'] = new NexusdException('hostshell.disabled', 403);
        $this->api('POST', $this->path(), $this->admin, $this->body($this->admin));
        $this->assertProblem(403, 'hostshell.disabled');
        self::assertContains('system.shell.denied', $this->auditActions());
        self::assertNotContains('system.shell.opened', $this->auditActions());

        $this->nexusd->failures['host.shell.open'] = new NexusdException('hostshell.busy', 409);
        $this->api('POST', $this->path(), $this->admin, $this->body($this->admin));
        $this->assertProblem(409, 'hostshell.busy');
    }

    public function testRootInsideACellNeedsContentAccessAReasonAndIsAuditedForTheCustomer(): void
    {
        $path = '/environments/'.$this->environment->getId().'/terminal-sessions';
        // the normal case stays the project user
        $this->api('POST', $path, $this->admin, ['cols' => 100, 'rows' => 30]);
        self::assertSame(201, $this->statusCode());
        self::assertArrayNotHasKey('asRoot', $this->nexusd->callsOf('terminal.open')[0]);

        $this->api('POST', $path, $this->admin, ['asRoot' => true]);
        self::assertSame(422, $this->statusCode(), 'root needs a reason');
        $this->api('POST', $path, $this->owner, ['asRoot' => true, 'reason' => 'Ich will root']);
        self::assertSame(403, $this->statusCode(), 'customers never get root');
        $support = $this->user('support@example.test', true, operatorRole: 'support');
        $this->api('POST', $path, $support, ['asRoot' => true, 'reason' => 'Fehlersuche im Kundenprojekt']);
        self::assertSame(403, $this->statusCode(), 'without content.access nobody gets root in a cell');

        $this->api('POST', $path, $this->admin, ['asRoot' => true, 'reason' => 'Fehlersuche: Dienst startet nicht']);
        self::assertSame(201, $this->statusCode());
        $opens = $this->nexusd->callsOf('terminal.open');
        self::assertTrue(end($opens)['asRoot']);
        // nexusd takes asRoot only from a support or system actor (BC-15): the operator acts as support, never as a plain user
        self::assertCount(1, $this->nexusd->rootActors);
        self::assertMatchesRegularExpression('/^support:/', $this->nexusd->rootActors[0]);
        $audit = array_values(array_filter($this->em->getRepository(AuditEvent::class)->findAll(), static fn (AuditEvent $e) => ($e->toArray()['action'] ?? '') === 'operator.terminal_root'));
        self::assertCount(1, $audit);
        $e = $audit[0]->toArray();
        self::assertSame($this->environment->subscriptionId(), $e['subscription_id'], 'visible in the access log of the customer');
        self::assertSame('Fehlersuche: Dienst startet nicht', ((array) $e['metadata'])['access_reason']);
    }
}
