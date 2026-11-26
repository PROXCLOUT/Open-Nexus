<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\DatabaseAdminSession;
use App\Entity\Service;
use App\Hosting\DbAdmin\DatabaseAdminSessions;
use App\System\Settings;

/** phpMyAdmin / Adminer in the browser: engine decides the tool, token only as hash, reauth and support grant, one session per service, expiry. */
final class DatabaseAdminTest extends HostingTestCase
{
    private function database(string $engine = 'mariadb', string $name = 'main-db'): string
    {
        $service = new Service($this->managed($this->environment), $name, 'database', ['engine' => $engine, 'version' => '1', 'databaseName' => 'main_db', 'sizeMB' => null, 'passwordRotatedAt' => null]);
        $service->setStatus('online');
        $this->em->persist($service);
        $this->em->flush();
        $this->nexusd->services[$this->environment->cellId()][$service->getWorkload()] = ['kind' => 'catalog', 'state' => 'running', 'health' => 'healthy', 'revision' => 'r', 'restarts' => 0];

        return $service->getId();
    }

    private function path(string $id): string
    {
        return "/services/{$id}/database/admin-session";
    }

    private function token(array $session): string
    {
        self::assertMatchesRegularExpression('#^(https://[a-z0-9.-]+)?/dbadmin/[A-Za-z0-9_-]{43}/$#', $session['url']);

        return rtrim(explode('/dbadmin/', $session['url'])[1], '/');
    }

    public function testTheEngineDecidesTheToolAndTheSessionNeverCarriesAPassword(): void
    {
        $maria = $this->database('mariadb');
        $session = $this->api('POST', $this->path($maria), $this->owner);
        self::assertSame(201, $this->statusCode(), json_encode($session));
        self::assertSame(['phpmyadmin', false, 15], [$session['tool'], $session['readOnly'], $session['idleMinutes']]);
        $call = $this->nexusd->callsOf('dbadmin.start')[0];
        self::assertSame(['phpmyadmin', 3600, 900, false, $this->token($session)], [$call['tool'], $call['ttlSeconds'], $call['idleSeconds'], $call['readOnly'], $call['sessionToken']]);
        self::assertStringNotContainsString('pw-', json_encode($call));
        self::assertStringStartsWith('cell-secret:', $call['credentialRef']);

        $pg = $this->database('postgres', 'pg-db');
        $session = $this->api('POST', $this->path($pg), $this->owner, ['readOnly' => true]);
        self::assertSame(['adminer', true], [$session['tool'], $session['readOnly']]);

        $this->api('POST', $this->path($pg), $this->owner, ['tool' => 'phpmyadmin']);
        $this->assertProblem(422, 'dbadmin.tool_unsupported');
        $this->api('POST', $this->path($maria), $this->owner, ['tool' => 'adminer']);
        $this->assertProblem(422, 'dbadmin.tool_unsupported');
    }

    public function testTheTokenIsStoredOnlyAsHashAndNeverAudited(): void
    {
        $id = $this->database();
        $session = $this->api('POST', $this->path($id), $this->owner);
        $token = $this->token($session);
        $row = $this->em->getRepository(DatabaseAdminSession::class)->findAll()[0];
        self::assertSame(hash('sha256', $token), $row->getTokenHash());
        $conn = $this->em->getConnection();
        foreach (['audit_events', 'jobs', 'events', 'notifications', 'database_admin_sessions'] as $table) {
            try {
                $rows = $conn->fetchAllAssociative('SELECT * FROM '.$table);
            } catch (\Throwable) {
                continue;
            }
            self::assertStringNotContainsString($token, json_encode($rows, \JSON_THROW_ON_ERROR), "token in {$table}");
        }
        $this->api('DELETE', $this->path($id), $this->owner);
        $actions = array_column($this->items('/system/audit?action=database.*', $this->operator), 'action');
        self::assertContains('database.admin_session.started', $actions);
        self::assertContains('database.admin_session.ended', $actions);
    }

    public function testReplaceDeleteAndExpiry(): void
    {
        $id = $this->database();
        $first = $this->api('POST', $this->path($id), $this->owner);
        $second = $this->api('POST', $this->path($id), $this->owner);
        self::assertNotSame($first['url'], $second['url']);
        self::assertCount(1, $this->nexusd->callsOf('dbadmin.stop'), 'the old session is stopped when it is replaced');
        $sessions = static::getContainer()->get(DatabaseAdminSessions::class);
        self::assertNull($sessions->find($this->token($first)));
        self::assertNotNull($sessions->find($this->token($second)));

        $this->api('DELETE', $this->path($id), $this->owner);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->nexusd->hosting->dbadmin);
        self::assertNull($sessions->find($this->token($second)));

        $this->api('POST', $this->path($id), $this->owner);
        self::assertSame(0, $sessions->expire());
        self::assertSame(1, $sessions->expire(new \DateTimeImmutable('+2 hours')));
        self::assertSame([], $this->nexusd->hosting->dbadmin);
    }

    /** Real host 2026-11-26: a deleted database left an expired session behind; `nexus:reconcile` crashed with EntityNotFoundException on every run */
    public function testReconcileSurvivesASessionOfADeletedService(): void
    {
        $id = $this->database();
        $this->api('POST', $this->path($id), $this->owner);
        $conn = $this->em->getConnection();
        $conn->executeStatement('PRAGMA foreign_keys = OFF');
        $conn->executeStatement('DELETE FROM services WHERE id = ?', [$id]); // SQLite: the cascade does not run, the session dangles
        $this->em->clear();
        $sessions = static::getContainer()->get(DatabaseAdminSessions::class);
        self::assertSame(1, $sessions->expire(new \DateTimeImmutable('+2 hours')));
        self::assertSame([], $this->em->getRepository(DatabaseAdminSession::class)->findAll());

        // the same through the whole run: nothing may stop it
        $this->api('POST', $this->path($this->database('mariadb', 'second')), $this->owner);
        $conn->executeStatement('UPDATE database_admin_sessions SET service_id = ?, expires_at = ?', ['01ZZZZZZZZZZZZZZZZZZZZZZZZ', '2000-01-01 00:00:00']);
        $this->em->clear();
        $reconciler = static::getContainer()->get(\App\Reconcile\Reconciler::class);
        $reconciler->run();
        self::assertSame([], $reconciler->failures());
        self::assertSame([], $this->em->getRepository(DatabaseAdminSession::class)->findAll());
    }

    public function testAnExpiredSessionInADeletedEnvironmentIsClosedWithoutCallingTheCell(): void
    {
        $id = $this->database();
        $this->api('POST', $this->path($id), $this->owner);
        $stops = count($this->nexusd->callsOf('dbadmin.stop'));
        $this->environment = $this->em->find(\App\Entity\Environment::class, $this->environment->getId());
        $this->environment->markDeleted(new \DateTimeImmutable('+7 days'));
        $this->em->flush();
        $sessions = static::getContainer()->get(DatabaseAdminSessions::class);
        self::assertSame(1, $sessions->expire(new \DateTimeImmutable('+2 hours')));
        self::assertCount($stops, $this->nexusd->callsOf('dbadmin.stop'));
    }

    public function testLogsOfAServiceInADeletedEnvironmentSayWhy(): void
    {
        $id = $this->database();
        $this->environment = $this->em->find(\App\Entity\Environment::class, $this->environment->getId());
        $this->environment->markDeleted(new \DateTimeImmutable('+7 days'));
        $this->em->flush();
        $this->api('GET', "/services/{$id}/logs", $this->owner);
        $this->assertProblem(409, 'environment.not_ready');
        self::assertSame('pending_deletion', $this->lastProblem()['params']['status']);
    }

    public function testRulesOfAccess(): void
    {
        $this->asSupport($this->operator);
        $id = $this->database();
        // another customer sees nothing; reauth is required; an operator needs a support grant
        $this->api('POST', $this->path($id), $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('DELETE', $this->path($id), $this->other);
        self::assertSame(404, $this->statusCode());
        $this->autoReauth = false;
        $this->api('POST', $this->path($id), $this->owner);
        $this->assertProblem(403, 'auth.reauth_required');
        $this->autoReauth = true;
        $this->api('POST', $this->path($id), $this->operator);
        $this->assertProblem(403, 'support.access_required');
        self::assertSame([], $this->nexusd->callsOf('dbadmin.start'));
        // not a database
        $web = $this->service($this->environment);
        $this->api('POST', $this->path($web->getId()), $this->owner);
        $this->assertProblem(409, 'service.kind_invalid');
    }

    public function testSettingsAndReadiness(): void
    {
        $id = $this->database();
        $settings = static::getContainer()->get(Settings::class);
        $settings->setJson('database.adminTools', ['enabled' => false]);
        $this->api('POST', $this->path($id), $this->owner);
        $this->assertProblem(403, 'dbadmin.disabled');
        $settings->setJson('database.adminTools', ['enabled' => true, 'tools' => ['adminer'], 'maxSessionMinutes' => 30, 'idleMinutes' => 10]);
        $this->api('POST', $this->path($id), $this->owner);
        $this->assertProblem(422, 'dbadmin.tool_unsupported');
        $settings->setJson('database.adminTools', ['maxSessionMinutes' => 30, 'idleMinutes' => 10]);
        $this->api('POST', $this->path($id), $this->owner);
        self::assertSame(201, $this->statusCode());
        self::assertSame([1800, 600], [$this->nexusd->callsOf('dbadmin.start')[0]['ttlSeconds'], $this->nexusd->callsOf('dbadmin.start')[0]['idleSeconds']]);

        $service = $this->em->find(Service::class, $id);
        $service->setStatus('provisioning');
        $this->em->flush();
        $this->api('POST', $this->path($id), $this->owner);
        $this->assertProblem(409, 'database.not_ready');
    }

    public function testTheDevelopmentPageKnowsOnlyRunningSessions(): void
    {
        $id = $this->database();
        $token = $this->token($this->api('POST', $this->path($id), $this->owner));
        $this->client->request('GET', '/dbadmin/'.$token.'/');
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('läuft auf dem echten Server', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString($token, (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/dbadmin/'.str_repeat('a', 43).'/');
        self::assertSame(404, $this->statusCode());
    }
}
