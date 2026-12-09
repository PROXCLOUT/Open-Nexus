<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The browser session of the panel as a cookie (HP-04): the sign-in token never reaches script-readable storage.
 *
 * - `__Host-nexus_session`: the session token. HttpOnly, Secure, SameSite=Strict, Path=/, no Domain (the `__Host-` prefix makes the browser enforce the last three).
 * - `__Host-nexus_csrf`: readable by the UI, not a secret of its own: HMAC of the session token under a key of its own (HP-07). A request authenticated by
 *   the cookie must repeat it in `X-Nexus-Csrf` for every method that changes something (double submit on top of SameSite=Strict). A forged value cannot be
 *   derived without the token, and another site can neither read the cookie nor send the header.
 *
 * API clients keep `Authorization: Bearer`; a request that carries the header is never judged by the cookie.
 */
final readonly class SessionCookie
{
    public const SESSION = '__Host-nexus_session';
    public const CSRF = '__Host-nexus_csrf';
    public const CSRF_HEADER = 'X-Nexus-Csrf';
    /** request attribute: the cookie session of this request has ended, the answer removes the cookies */
    public const CLEAR = '_clear_session_cookie';

    public function __construct(private Keys $keys)
    {
    }

    public function csrfFor(string $token): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $token, $this->keys->key(Keys::CSRF), true)), '+/', '-_'), '=');
    }

    public function attach(Response $response, string $token, \DateTimeImmutable $expiresAt): Response
    {
        $response->headers->setCookie(self::cookie(self::SESSION, $token, $expiresAt, true));
        $response->headers->setCookie(self::cookie(self::CSRF, $this->csrfFor($token), $expiresAt, false));

        return $response;
    }

    public function clear(Response $response): Response
    {
        $past = new \DateTimeImmutable('@1');
        $response->headers->setCookie(self::cookie(self::SESSION, '', $past, true));
        $response->headers->setCookie(self::cookie(self::CSRF, '', $past, false));

        return $response;
    }

    #[AsEventListener(KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && $event->getRequest()->attributes->get(self::CLEAR)) {
            $this->clear($event->getResponse());
        }
    }

    /** The token of a cookie-authenticated request, null if the request does not use the cookie (a Bearer header always wins). */
    public static function token(Request $request): ?string
    {
        if ($request->headers->has('Authorization')) {
            return null;
        }
        $token = $request->cookies->get(self::SESSION);

        return is_string($token) && $token !== '' && strlen($token) <= 200 ? $token : null;
    }

    /** True if a cookie-authenticated request may go ahead: reads freely, writes only with the matching `X-Nexus-Csrf`. */
    public function csrfOk(Request $request, string $token): bool
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        $sent = (string) $request->headers->get(self::CSRF_HEADER);

        return $sent !== '' && hash_equals($this->csrfFor($token), $sent);
    }

    private static function cookie(string $name, string $value, \DateTimeImmutable $expires, bool $httpOnly): Cookie
    {
        return Cookie::create($name, $value, $expires, '/', null, true, $httpOnly, false, Cookie::SAMESITE_STRICT);
    }
}
