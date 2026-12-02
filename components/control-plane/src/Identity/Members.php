<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\PasswordLink;
use App\Entity\Membership;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\Role;
use App\Security\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Users with a role on a customer (owner, admin) or on a subscription (developer, editor, readonly): list, invite by
 * e-mail or link (single use, `POST /auth/set-password`, see `PasswordLinks`), change role, remove.
 */
final readonly class Members
{
    private const CUSTOMER_ROLES = [Role::Owner, Role::Admin];
    private const SUBSCRIPTION_ROLES = [Role::Developer, Role::Editor, Role::Readonly];

    public function __construct(
        private EntityManagerInterface $em,
        private UserFactory $users,
        private PasswordLinks $links,
    ) {
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int} */
    public function page(Page $page, Customer|Subscription $scope): array
    {
        $qb = $this->em->createQueryBuilder()->select('m')->from(Membership::class, 'm')->join('m.user', 'u');
        $scope instanceof Customer
            ? $qb->where('m.customer = :scope AND m.subscription IS NULL')
            : $qb->where('m.subscription = :scope');

        return $page->query(
            $qb->setParameter('scope', $scope), 'm', ['u.email', 'u.name'],
            ['email' => 'u.email', 'name' => 'u.name', 'role' => 'm.role', 'createdAt' => 'm.createdAt'], 'email',
            self::view(...),
        );
    }

    /**
     * Invites by e-mail and/or link (`sendEmail`, `returnLink`, `expiresInHours`).
     *
     * @return array{membership: Membership, passwordLink: array<string, mixed>}
     *
     * @throws ProblemException 409 user.exists, 422 validation.failed, 403 password_link.*
     */
    public function invite(Customer|Subscription $scope, Body $body, User $inviter): array
    {
        $email = $body->email('email');
        $role = $this->role($body, $scope);
        $customer = $scope instanceof Customer ? $scope : $scope->getCustomer();
        $options = $this->links->options($body, null, PasswordLink::INVITE); // validate everything before an account is created

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user !== null && $this->membership($scope, $user) !== null) {
            throw ProblemException::conflict('user.exists');
        }
        $user !== null && $this->links->assertMayLink($inviter, $user, $customer, $options['return']);
        $user ??= $this->users->create($email, $body->optionalString('name', 1, 255) ?? $email, null, $customer->getLocale());

        $membership = new Membership($user, $role, $scope instanceof Customer ? $scope : null, $scope instanceof Subscription ? $scope : null, true);
        $this->em->persist($membership);
        $this->em->flush();

        return ['membership' => $membership, 'passwordLink' => $this->link($user, $inviter, $scope, $body, PasswordLink::INVITE)];
    }

    /**
     * A link to set the password of a member (invitation again, or reset), by e-mail and/or to copy. Ends every older link of the user.
     *
     * @return array<string, mixed> `PasswordLinkResult`
     *
     * @throws ProblemException 403 password_link.*, 422 validation.failed
     */
    public function link(User $target, User $actor, Customer|Subscription $scope, Body $body, ?string $forcePurpose = null): array
    {
        $o = $this->links->options($body, $target, $forcePurpose);
        $customer = $scope instanceof Customer ? $scope : $scope->getCustomer();
        $subscription = $scope instanceof Subscription ? $scope : null;
        $this->links->assertMayLink($actor, $target, $customer, $o['return']);

        return $this->links->deliver($target, $actor, $o, $customer, $subscription, ['inviter' => $actor->getName(), 'customer' => $customer->getName(), 'subscription' => $subscription?->getName() ?? '']);
    }

    public function find(Customer|Subscription $scope, string $userId, string $notFound): Membership
    {
        $user = $this->em->find(User::class, $userId);

        return ($user === null ? null : $this->membership($scope, $user)) ?? throw ProblemException::notFound($notFound);
    }

    /**
     * Role, status (`active`/`disabled`: deactivate and reactivate, an invitation is not touched) and name of a member; every part optional.
     * The name belongs to the account: only for users that have nothing outside this customer (or for an operator).
     *
     * @return list<string> what changed (`role`, `status`, `name`)
     *
     * @throws ProblemException 409 customer.last_owner, 403 password_link.shared_user, 422 validation.failed
     */
    public function update(Membership $membership, Body $body, Customer|Subscription $scope, User $actor): array
    {
        $changed = [];
        if ($body->has('role') && ($role = $this->role($body, $scope)) !== $membership->getRole()) {
            $membership->getRole() === Role::Owner && $role !== Role::Owner && $this->assertNotLastOwner($membership);
            $membership->setRole($role);
            $changed[] = 'role';
        }
        $status = $body->optionalString('status', 1, 10);
        $status === null || in_array($status, ['active', 'disabled'], true) || throw ProblemException::invalid('status', 'active or disabled');
        if ($status !== null && $status !== $membership->getStatus() && $membership->getStatus() !== 'invited') {
            if ($status === 'disabled') {
                $membership->getRole() === Role::Owner && $this->assertAnotherActiveOwner($membership);
                $membership->disable();
            } else {
                $membership->activate();
            }
            $changed[] = 'status';
        }
        $name = $body->optionalString('name', 1, 255);
        if ($name !== null && $name !== $membership->getUser()->getName()) {
            $customer = $scope instanceof Customer ? $scope : $scope->getCustomer();
            $actor->isOperator() || $this->onlyIn($membership->getUser(), $customer) || throw new ProblemException(403, 'password_link.shared_user');
            $membership->getUser()->setName($name);
            $changed[] = 'name';
        }
        $this->em->flush();

        return $changed;
    }

    /** @throws ProblemException 409 customer.last_owner */
    public function changeRole(Membership $membership, Body $body, Customer|Subscription $scope): void
    {
        $role = $this->role($body, $scope);
        $membership->getRole() === Role::Owner && $role !== Role::Owner && $this->assertNotLastOwner($membership);
        $membership->setRole($role);
        $this->em->flush();
    }

    /** What a person's sign-in looks like to the customer: second factors and the last successful sign-in @return array{totp: bool, passkeys: int, lastLoginAt: string|null} */
    public function security(User $user): array
    {
        $last = $this->em->createQuery('SELECT MAX(e.at) FROM '.\App\Entity\LoginEvent::class.' e WHERE e.userId = :u AND e.result = :r')->setParameter('u', $user->getId())->setParameter('r', 'success')->getSingleScalarResult();

        return [
            'totp' => $this->em->getRepository(\App\Entity\TotpCredential::class)->findOneBy(['user' => $user])?->isConfirmed() === true,
            'passkeys' => $this->em->getRepository(\App\Entity\Passkey::class)->count(['user' => $user]),
            'lastLoginAt' => $last === null ? null : Wire::iso(new \DateTimeImmutable((string) $last, new \DateTimeZone('UTC'))),
        ];
    }

    /** Removing a customer user also removes their subscription roles within that customer. @throws ProblemException 409 customer.last_owner */
    public function remove(Membership $membership): void
    {
        $membership->getRole() === Role::Owner && $this->assertNotLastOwner($membership);
        if ($membership->getCustomer() !== null && $membership->getSubscription() === null) {
            $this->em->createQuery('DELETE '.Membership::class.' m WHERE m.user = :u AND m.subscription IN (SELECT s.id FROM '.Subscription::class.' s WHERE s.customer = :c)')
                ->setParameter('u', $membership->getUser())->setParameter('c', $membership->getCustomer())->execute();
        }
        $this->em->remove($membership);
        $this->em->flush();
    }

    /** @return array<string, mixed> CustomerUser / SubscriptionMember */
    public static function view(Membership $m): array
    {
        return [
            'userId' => $m->getUser()->getId(),
            'email' => $m->getUser()->getEmail(),
            'name' => $m->getUser()->getName(),
            'role' => $m->getRole()->value,
            'status' => $m->getStatus(),
            'createdAt' => Wire::iso($m->getCreatedAt()),
        ];
    }

    private function role(Body $body, Customer|Subscription $scope): Role
    {
        $allowed = $scope instanceof Customer ? self::CUSTOMER_ROLES : self::SUBSCRIPTION_ROLES;
        $role = $body->enum('role', Role::class);

        return in_array($role, $allowed, true) ? $role : throw ProblemException::invalid('role', 'one of: '.implode(', ', array_map(static fn (Role $r) => $r->value, $allowed)));
    }

    private function membership(Customer|Subscription $scope, User $user): ?Membership
    {
        foreach ($user->getMemberships() as $m) {
            if ($scope instanceof Subscription ? $m->getSubscription()?->getId() === $scope->getId() : ($m->getCustomer()?->getId() === $scope->getId() && $m->getSubscription() === null)) {
                return $m;
            }
        }

        return null;
    }

    private function onlyIn(User $user, Customer $customer): bool
    {
        foreach ($user->getMemberships() as $m) {
            if (($m->getCustomer() ?? $m->getSubscription()?->getCustomer())?->getId() !== $customer->getId()) {
                return false;
            }
        }

        return true;
    }

    private function assertAnotherActiveOwner(Membership $membership): void
    {
        $others = array_filter($this->em->getRepository(Membership::class)->findBy(['customer' => $membership->getCustomer(), 'role' => Role::Owner, 'subscription' => null, 'status' => 'active']), static fn (Membership $m) => $m->getId() !== $membership->getId());
        $others !== [] || throw ProblemException::conflict('customer.last_owner');
    }

    /**
     * Demoting or removing an owner: an active one needs another *active* owner (a deactivated owner is no owner who stays), a deactivated or
     * invited one only needs any other owner so the customer is never left without.
     */
    private function assertNotLastOwner(Membership $membership): void
    {
        if ($membership->isActive()) {
            $this->assertAnotherActiveOwner($membership);

            return;
        }
        $owners = $this->em->getRepository(Membership::class)->count(['customer' => $membership->getCustomer(), 'role' => Role::Owner, 'subscription' => null]);
        $owners > 1 || throw ProblemException::conflict('customer.last_owner');
    }
}
