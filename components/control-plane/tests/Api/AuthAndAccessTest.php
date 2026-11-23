<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\ApiTestCase;

final class AuthAndAccessTest extends ApiTestCase
{
    public function testHealthIsPublic(): void
    {
        self::assertTrue($this->api('GET', '/health')['ok']);
    }

    public function testLoginReturnsTokenThatAuthenticates(): void
    {
        $user = $this->user('a@example.test');
        $login = $this->api('POST', '/auth/login', null, ['email' => 'a@example.test', 'password' => 'pw']);
        self::assertSame(200, $this->statusCode());
        self::assertArrayHasKey('expiresAt', $login);

        $me = $this->api('GET', '/me', $user);
        self::assertSame('a@example.test', $me['email']);
        self::assertSame([], $me['capabilities']);
    }

    public function testWrongPasswordAndMissingTokenAreProblems(): void
    {
        $this->user('a@example.test');
        $problem = $this->api('POST', '/auth/login', null, ['email' => 'a@example.test', 'password' => 'nope']);
        self::assertSame(401, $this->statusCode());
        self::assertSame('auth.invalid_credentials', $problem['code']);
        self::assertStringContainsString('application/problem+json', $this->client->getResponse()->headers->get('Content-Type'));

        $problem = $this->api('GET', '/projects');
        self::assertSame(401, $this->statusCode());
        self::assertSame('auth.unauthorized', $problem['code']);
    }

    public function testCustomerCannotSeeOtherProjectOrSystem(): void
    {
        $kunde = $this->user('kunde@example.test');
        $other = $this->user('other@example.test');
        $mine = $this->project('Mine', $kunde);
        $theirs = $this->project('Theirs', $other);

        self::assertCount(1, $this->api('GET', '/projects', $kunde));
        self::assertSame('Mine', $this->api('GET', '/projects/'.$mine->getId(), $kunde)['name']);

        $this->api('GET', '/projects/'.$theirs->getId(), $kunde);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', '/projects/'.$theirs->getId().'/snapshots', $kunde);
        self::assertSame(404, $this->statusCode());

        foreach (['/system/nodes', '/system/cells', '/system/audit', '/system/updates'] as $path) {
            $this->api('GET', $path, $kunde);
            self::assertSame(403, $this->statusCode(), $path);
        }
    }

    public function testOperatorSeesSystemButNotProjectData(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $project = $this->project('Mine', $this->user('kunde@example.test'));

        self::assertSame('fake', $this->api('GET', '/system/nodes', $operator)[0]['name']);
        self::assertContains('system.update', $this->api('GET', '/me', $operator)['capabilities']);
        $this->api('GET', '/projects/'.$project->getId(), $operator);
        self::assertSame(404, $this->statusCode());
    }

    public function testRoleLimitsActions(): void
    {
        $owner = $this->user('owner@example.test');
        $readonly = $this->user('ro@example.test');
        $project = $this->project('Shop', $owner);
        $this->em->persist(new \App\Entity\Membership($readonly, $project, \App\Security\Role::Readonly));
        $this->em->flush();

        $this->api('GET', '/projects/'.$project->getId(), $readonly);
        self::assertSame(200, $this->statusCode());
        $this->api('POST', '/projects/'.$project->getId().'/snapshots', $readonly);
        self::assertSame(403, $this->statusCode());
    }

    public function testProblemTitleIsLocalized(): void
    {
        $header = $this->api('POST', '/auth/login', null, ['email' => 'x@example.test', 'password' => 'x'], ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertSame('E-mail or password is incorrect.', $header['title']);
        $default = $this->api('POST', '/auth/login', null, ['email' => 'x@example.test', 'password' => 'x'], ['HTTP_ACCEPT_LANGUAGE' => 'ja']); // unsupported: falls back to de
        self::assertSame('E-Mail oder Passwort ist falsch.', $default['title']);
        $de = $this->api('GET', '/projects/unknown', $this->user('de@example.test'));
        self::assertSame('Projekt nicht gefunden.', $de['title']);

        $en = $this->api('GET', '/projects/unknown', $this->user('en@example.test', locale: 'en'));
        self::assertSame('Project not found.', $en['title']);

    }
}
