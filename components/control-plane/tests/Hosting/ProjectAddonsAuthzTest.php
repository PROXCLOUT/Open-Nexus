<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Security\Role;

/** Extensions and packages of a project, database admin sessions and external database access: foreign customer 404, editor (no `*.manage`) 403, owner happy path. */
final class ProjectAddonsAuthzTest extends HostingTestCase
{
    private ?\App\Entity\User $editorUser = null;

    private function editor(): \App\Entity\User
    {
        if ($this->editorUser === null) {
            $this->editorUser = $this->user('editor@example.test');
            $this->member($this->editorUser, $this->subscription, Role::Editor);
        }

        return $this->editorUser;
    }

    /** @return array<string, mixed> */
    private function extension(): array
    {
        $job = $this->api('POST', '/projects/'.$this->environment->getProject()->getId().'/extensions', $this->owner, ['storeItemId' => 'opennexus.uptime-probe', 'version' => '1.1.0', 'acceptPermissions' => ['service.read'], 'acceptEgress' => [], 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $this->api('GET', '/projects/'.$this->environment->getProject()->getId().'/extensions/'.$job['resource']['id'], $this->owner);
    }

    public function testExtensionOperations(): void
    {
        $ext = $this->extension();
        $one = '/projects/'.$this->environment->getProject()->getId().'/extensions/'.$ext['id'];
        self::assertSame(1, $this->api('GET', '/projects/'.$this->environment->getProject()->getId().'/extensions', $this->owner)['total']);
        self::assertSame('active', $this->api('GET', $one, $this->owner)['status']);

        $editor = $this->editor();
        $this->api('GET', $one, $editor);
        self::assertSame(200, $this->statusCode(), 'editors may look');
        $writes = [['PATCH', $one, ['enabled' => false]], ['DELETE', $one, ['confirm' => true]], ['POST', $one.'/update', ['confirm' => true]], ['POST', $one.'/purge', ['confirm' => true]]];
        foreach ($writes as [$method, $path, $body]) {
            $this->api($method, $path, $editor, $body);
            self::assertSame(403, $this->statusCode(), 'editor '.$method.' '.$path);
        }
        foreach (array_merge([['GET', '/projects/'.$this->environment->getProject()->getId().'/extensions', []], ['GET', $one, []]], $writes) as [$method, $path, $body]) {
            $this->api($method, $path, $this->other, $body);
            self::assertSame(404, $this->statusCode(), 'other '.$method.' '.$path);
        }
        self::assertSame('active', $this->api('GET', $one, $this->owner)['status'], 'untouched');

        $this->api('PATCH', $one, $this->owner, ['enabled' => false]);
        self::assertSame('disabled', $this->api('GET', $one, $this->owner)['status']);
        $this->api('POST', $one.'/update', $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'extension.up_to_date');
        $this->api('DELETE', $one, $this->owner, ['confirm' => true]);
        self::assertSame('removed', $this->api('GET', $one, $this->owner)['status']);
        $this->api('POST', $one.'/purge', $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202, 204]);
    }

    public function testPackageOperations(): void
    {
        $service = $this->service($this->environment);
        $pkgs = '/projects/'.$this->environment->getProject()->getId().'/packages';
        $body = ['source' => 'npm', 'name' => 'left-pad', 'environmentId' => $this->environment->getId(), 'serviceId' => $service->getId()];
        $plan = $this->api('POST', $pkgs, $this->owner, $body);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        $job = $this->api('POST', $pkgs, $this->owner, $body + ['confirm' => true, 'version' => '1.2.3', 'integrity' => $plan['resolved']['integrity']]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $one = $pkgs.'/'.$job['resource']['id'];

        $editor = $this->editor(); // package.read yes, package.manage no
        $this->api('GET', $one, $editor);
        self::assertSame(200, $this->statusCode());
        $writes = [['POST', $pkgs, $body + ['confirm' => true]], ['PATCH', $one, ['enabled' => false]], ['DELETE', $one, ['confirm' => true]]];
        foreach ($writes as [$method, $path, $payload]) {
            $this->api($method, $path, $editor, $payload);
            self::assertSame(403, $this->statusCode(), 'editor '.$method.' '.$path);
            $this->api($method, $path, $this->other, $payload);
            self::assertSame(404, $this->statusCode(), 'other '.$method.' '.$path);
        }
        self::assertSame('active', $this->api('GET', $one, $this->owner)['status'], 'untouched');

        $this->api('PATCH', $one, $this->owner, ['enabled' => false]);
        self::assertSame(202, $this->statusCode());
        $this->api('DELETE', $one, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
    }

    private function dbServiceId(): string
    {
        $service = new \App\Entity\Service($this->managed($this->environment), 'main-db', 'database', ['engine' => 'mariadb', 'version' => '1', 'databaseName' => 'main_db', 'sizeMB' => null, 'passwordRotatedAt' => null, 'connection' => ['host' => 'main-db', 'port' => 3306, 'database' => 'main_db', 'username' => 'main_db']]);
        $service->setStatus('online');
        $this->em->persist($service);
        $this->em->flush();
        $this->nexusd->services[$this->environment->cellId()][$service->getWorkload()] = ['kind' => 'catalog', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0];

        return $service->getId();
    }

    public function testDatabaseAdminSessionIsForDevelopersOfThisSubscriptionOnly(): void
    {
        $db = '/services/'.$this->dbServiceId().'/database';
        $session = $this->api('POST', $db.'/admin-session', $this->owner);
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertStringContainsString('/dbadmin/', $session['url']);
        $this->api('POST', $db.'/admin-session', $this->editor());
        self::assertSame(403, $this->statusCode());
        $this->api('POST', $db.'/admin-session', $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', $db.'/admin-session', $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', $db.'/admin-session', $this->editor());
        self::assertSame(403, $this->statusCode());
        $this->api('DELETE', $db.'/admin-session', $this->owner);
        self::assertSame(204, $this->statusCode());
    }

    public function testDatabaseExternalAccessNeedsManageAndTheOperatorSwitch(): void
    {
        $db = '/services/'.$this->dbServiceId().'/database';
        $state = $this->api('GET', $db.'/external-access', $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertFalse($state['enabled']);
        self::assertFalse($state['allowed'], 'off until the operator allows it for the subscription');

        $this->api('PUT', $db.'/external-access', $this->owner, ['enabled' => true, 'allowedSources' => ['203.0.113.7']]);
        self::assertContains($this->statusCode(), [403, 409, 422], 'not allowed for this subscription');
        $editor = $this->editor();
        $this->api('GET', $db.'/external-access', $editor);
        self::assertSame(200, $this->statusCode());
        $this->api('PUT', $db.'/external-access', $editor, ['enabled' => true, 'allowedSources' => ['203.0.113.7']]);
        self::assertSame(403, $this->statusCode());
        foreach ([['GET', []], ['PUT', ['enabled' => true, 'allowedSources' => ['203.0.113.7']]]] as [$method, $payload]) {
            $this->api($method, $db.'/external-access', $this->other, $payload);
            self::assertSame(404, $this->statusCode(), 'other '.$method);
        }
        self::assertSame([], array_filter($this->nexusd->hosting->ports, static fn (array $f) => $f['role'] === 'db'), 'no port was opened');
    }
}
