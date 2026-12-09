<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Auth\Authentication;
use App\Entity\PasswordLink;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\SecuritySettings;
use App\Security\SessionCookie;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The public side of the links to set a password (`PasswordLinks`): look at a link, set the password with it, and "forgot password".
 * The sign-in after the new password is the same as everywhere: a user with a second factor still gets the MFA step; the IP allow list applies.
 */
final class PasswordLinkController
{
    /** a second request for the same account within this time sends no second mail (mail flood) */
    private const COOLDOWN = '-2 minutes';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PasswordLinks $links,
        private readonly Authentication $auth,
        private readonly SecuritySettings $settings,
        private readonly EventDispatcherInterface $events,
        private readonly SessionCookie $cookie,
    ) {
    }

    /** What the person at the link needs to know before typing a password */
    #[Op('POST', '/auth/set-password/check', 'checkPasswordLink', 'public')]
    public function check(Request $request): JsonResponse
    {
        $token = Body::from($request)->string('token', 1, 200);
        $this->auth->throttle('setpw-check');
        $link = $this->links->find($token) ?? throw ProblemException::notFound('password_link.invalid');

        return new JsonResponse(['purpose' => $link->getPurpose(), 'name' => $link->getUser()->getName(), 'email' => $link->getUser()->getEmail(), 'hasPassword' => $link->getUser()->hasPassword(), 'expiresAt' => Wire::iso($link->getExpiresAt())]);
    }

    /** Sets the password with the link (single use), activates the invited roles of an invitation and signs in (or starts the MFA step). */
    #[Op('POST', '/auth/set-password', 'setPassword', 'public')]
    public function setPassword(Request $request): JsonResponse
    {
        $body = Body::from($request);
        $token = $body->string('token', 1, 200);
        $password = $body->string('password', 12, 1000);
        $name = $body->optionalString('name', 1, 255);

        $limiter = $this->auth->limit('setpw|'.substr(hash('sha256', $token), 0, 16));
        $link = $this->links->find($token);
        if ($link === null) {
            $this->auth->fail(null, 'failed', 'password', 'password_link.invalid');
            throw ProblemException::notFound('password_link.invalid');
        }
        $target = $link->getUser();
        if (!$this->settings->ipAllowed($target, $this->auth->ip())) {
            $this->auth->fail($target, 'blocked', 'password', 'auth.ip_not_allowed');
            throw new ProblemException(403, 'auth.ip_not_allowed');
        }
        $purpose = $link->getPurpose();
        $user = $this->links->complete($link, $password, $name);
        $limiter->reset();
        $customer = $this->links->customerOf($user);
        $this->links->audit($purpose === PasswordLink::INVITE ? 'invite.link.used' : 'password.reset.used', $user, $user, $link, $customer, null);

        if ($this->auth->hasSecondFactor($user)) {
            return new JsonResponse($this->auth->startMfa($user));
        }
        $issued = $this->auth->startSession($user, $purpose === PasswordLink::INVITE ? 'invitation' : 'password', false, 'password');

        return $this->cookie->attach(new JsonResponse(['token' => $issued['token'], 'expiresAt' => Wire::iso($issued['expiresAt'])]), $issued['token'], $issued['expiresAt']); // HP-04
    }

    /** "Forgot password": always the same answer, whether the address belongs to an account or not; the mail goes out after the response. */
    #[Op('POST', '/auth/password-reset', 'requestPasswordReset', 'public')]
    public function request(Request $request): JsonResponse
    {
        $email = mb_strtolower(Body::from($request)->string('email', 3, 255));
        $this->auth->throttle('forgot');
        $this->auth->limit('forgot|'.substr(hash('sha256', $email), 0, 16)); // counts every request: not an attempt that can "succeed"

        $listener = function () use ($email, &$listener): void {
            $this->events->removeListener(KernelEvents::TERMINATE, $listener);
            try {
                $this->sendReset($email);
            } catch (\Throwable) {
                // the answer is already out; nothing to tell the requester
            }
        };
        $this->events->addListener(KernelEvents::TERMINATE, $listener);

        return new JsonResponse(['accepted' => true], 202);
    }

    private function sendReset(string $email): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null) {
            return;
        }
        // a link a person created (operator, owner) is not replaced by a stranger typing the address within the first hour
        $own = (int) $this->em->getRepository(PasswordLink::class)->createQueryBuilder('l')->select('COUNT(l.id)')
            ->where('l.user = :u AND l.createdBy IS NOT NULL AND l.usedAt IS NULL AND l.revokedAt IS NULL AND l.expiresAt > :now AND l.createdAt > :t')
            ->setParameter('u', $user)->setParameter('now', new \DateTimeImmutable())->setParameter('t', new \DateTimeImmutable('-1 hour'))->getQuery()->getSingleScalarResult();
        if ($own > 0) {
            return;
        }
        $recent = $this->em->getRepository(PasswordLink::class)->createQueryBuilder('l')->select('COUNT(l.id)')
            ->where('l.user = :u AND l.createdBy IS NULL AND l.createdAt > :t')->setParameter('u', $user)->setParameter('t', new \DateTimeImmutable(self::COOLDOWN))
            ->getQuery()->getSingleScalarResult();
        if ((int) $recent > 0) {
            return;
        }
        $purpose = $user->hasPassword() ? PasswordLink::RESET : PasswordLink::INVITE;
        ['entity' => $link, 'url' => $url] = $this->links->issue($user, $purpose, null, 1);
        $customer = $this->links->customerOf($user);
        $this->links->audit('password.reset.requested', $user, null, $link, $customer, null, ['hours' => 1]);
        $sent = $this->links->mail($user, $link, $url);
        $this->links->audit($sent ? 'password.reset.sent' : 'password.reset.send_failed', $user, null, $link, $customer, null, [], $sent ? 'success' : 'failure');
    }
}
