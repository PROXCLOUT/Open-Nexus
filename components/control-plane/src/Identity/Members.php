<?php

declare(strict_types=1);

namespace App\Identity;

use App\Api\Body;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Invitation;
use App\Entity\Membership;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\Role;
use App\Security\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Users with a role on a customer (owner, admin) or on a subscription (developer, editor, readonly): list, invite by
 * e-mail (one-time link, `POST /auth/accept-invitation`), change role, remove.
 */
final readonly class Members
{
    private const CUSTOMER_ROLES = [Role::Owner, Role::Admin];
    private const SUBSCRIPTION_ROLES = [Role::Developer, Role::Editor, Role::Readonly];

    public function __construct(
        private EntityManagerInterface $em,
        private UserFactory $users,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $baseUri,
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

    /** @throws ProblemException 409 user.exists, 422 validation.failed */
    public function invite(Customer|Subscription $scope, Body $body, User $inviter): Membership
    {
        $email = $body->email('email');
        $role = $this->role($body, $scope);
        $customer = $scope instanceof Customer ? $scope : $scope->getCustomer();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user !== null && $this->membership($scope, $user) !== null) {
            throw ProblemException::conflict('user.exists');
        }
        $user ??= $this->users->create($email, $body->optionalString('name', 1, 255) ?? $email, null, $customer->getLocale());

        $membership = new Membership($user, $role, $scope instanceof Customer ? $scope : null, $scope instanceof Subscription ? $scope : null, true);
        $token = bin2hex(random_bytes(24));
        $this->em->persist($membership);
        $this->em->persist(new Invitation($membership, hash('sha256', $token)));
        $this->em->flush();
        $this->mail($user, $inviter, $scope, $token);

        return $membership;
    }

    public function find(Customer|Subscription $scope, string $userId, string $notFound): Membership
    {
        $user = $this->em->find(User::class, $userId);

        return ($user === null ? null : $this->membership($scope, $user)) ?? throw ProblemException::notFound($notFound);
    }

    /** @throws ProblemException 409 customer.last_owner */
    public function changeRole(Membership $membership, Body $body, Customer|Subscription $scope): void
    {
        $role = $this->role($body, $scope);
        $membership->getRole() === Role::Owner && $role !== Role::Owner && $this->assertNotLastOwner($membership);
        $membership->setRole($role);
        $this->em->flush();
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

    private function assertNotLastOwner(Membership $membership): void
    {
        $owners = $this->em->getRepository(Membership::class)->count(['customer' => $membership->getCustomer(), 'role' => Role::Owner, 'subscription' => null]);
        $owners > 1 || throw ProblemException::conflict('customer.last_owner');
    }

    private function mail(User $user, User $inviter, Customer|Subscription $scope, string $token): void
    {
        $locale = $user->getLocale();
        $params = [
            '{inviter}' => $inviter->getName(),
            '{customer}' => $scope instanceof Customer ? $scope->getName() : $scope->getCustomer()->getName(),
            '{subscription}' => $scope instanceof Subscription ? $scope->getName() : '',
            '{link}' => rtrim($this->baseUri, '/').'/accept-invitation?token='.$token,
        ];
        $this->mailer->send((new Email())
            ->from(new Address($this->from, 'OpenNexus'))
            ->to(new Address($user->getEmail(), $user->getName()))
            ->subject($this->translator->trans('mail.invitation.subject', $params, 'messages', $locale))
            ->text($this->translator->trans('mail.invitation.body', $params, 'messages', $locale)));
    }
}
