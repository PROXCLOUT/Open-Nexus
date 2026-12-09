<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\SessionCookie;
use App\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Cookie;

/** HP-04: the browser session as an HttpOnly cookie with double-submit CSRF; Bearer stays for API clients. */
final class SessionCookieTest extends ApiTestCase
{
    /** @return array<string, Cookie> */
    private function setCookies(): array
    {
        $out = [];
        foreach ($this->client->getResponse()->headers->getCookies() as $c) {
            $out[$c->getName()] = $c;
        }

        return $out;
    }

    /** The test client keeps the cookies of every sign-in: only the one given here counts */
    private function useCookie(string $token): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();
        $jar->set(new \Symfony\Component\BrowserKit\Cookie(SessionCookie::SESSION, $token));
    }

    private function withCookie(string $method, string $path, string $token, ?string $csrf, array $body = []): array
    {
        $this->useCookie($token);
        $server = [];
        $csrf === null || $server['HTTP_X_NEXUS_CSRF'] = $csrf;

        return $this->rawApi($method, $path, $body, $server);
    }

    public function testLoginSetsAStrictHttpOnlyCookieAndTheCookieAuthenticates(): void
    {
        $user = $this->user('cookie@example.test');
        $token = $this->login($user);
        $cookies = $this->setCookies();
        $session = $cookies[SessionCookie::SESSION] ?? self::fail('no session cookie');
        self::assertSame($token, $session->getValue());
        self::assertTrue($session->isHttpOnly());
        self::assertTrue($session->isSecure());
        self::assertSame('strict', $session->getSameSite());
        self::assertSame('/', $session->getPath());
        self::assertNull($session->getDomain());
        $csrf = $cookies[SessionCookie::CSRF] ?? self::fail('no csrf cookie');
        self::assertFalse($csrf->isHttpOnly(), 'the UI must read it');
        self::assertNotSame($token, $csrf->getValue());

        $me = $this->withCookie('GET', '/me', $token, null);
        self::assertSame(200, $this->statusCode());
        self::assertSame('cookie@example.test', $me['email']);
    }

    public function testWritesNeedTheMatchingCsrfHeader(): void
    {
        $token = $this->login($this->user('csrf@example.test'));
        $csrf = $this->setCookies()[SessionCookie::CSRF]->getValue();

        $this->withCookie('PATCH', '/me', $token, null, ['locale' => 'en']);
        $this->assertProblem(403, 'auth.csrf_failed');
        $this->withCookie('PATCH', '/me', $token, 'x'.$csrf, ['locale' => 'en']);
        $this->assertProblem(403, 'auth.csrf_failed');
        $other = $this->login($this->user('other@example.test'));
        $this->withCookie('PATCH', '/me', $token, $this->setCookies()[SessionCookie::CSRF]->getValue(), ['locale' => 'en']);
        $this->assertProblem(403, 'auth.csrf_failed');
        self::assertNotSame('', $other);

        $me = $this->withCookie('PATCH', '/me', $token, $csrf, ['locale' => 'en']);
        self::assertSame(200, $this->statusCode());
        self::assertSame('en', $me['locale']);
    }

    public function testOnlySignInSessionsAndLogoutClears(): void
    {
        $user = $this->user('only@example.test');
        $token = $this->login($user);
        $csrf = $this->setCookies()[SessionCookie::CSRF]->getValue();

        $this->withCookie('GET', '/me', 'nxi_'.str_repeat('a', 40), null);
        self::assertSame(401, $this->statusCode());

        $this->withCookie('POST', '/auth/logout', $token, $csrf);
        self::assertSame(204, $this->statusCode());
        $cleared = $this->setCookies()[SessionCookie::SESSION];
        self::assertSame('', (string) $cleared->getValue());
        self::assertTrue($cleared->isCleared());

        $this->withCookie('GET', '/me', $token, null);
        self::assertSame(401, $this->statusCode());
        self::assertTrue($this->setCookies()[SessionCookie::SESSION]->isCleared(), 'a dead cookie is removed');
    }

    public function testBearerWinsOverTheCookie(): void
    {
        $a = $this->login($this->user('a@example.test'));
        $b = $this->login($this->user('b@example.test'));
        $this->useCookie($a);
        $me = $this->rawApi('GET', '/me', [], ['HTTP_AUTHORIZATION' => 'Bearer '.$b]);
        self::assertSame('b@example.test', $me['email']);
    }
}
