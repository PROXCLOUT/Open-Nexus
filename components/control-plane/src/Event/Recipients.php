<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Event;
use App\Entity\Membership;
use App\Entity\User;
use App\Security\Capabilities;
use App\Security\Role;
use Doctrine\ORM\EntityManagerInterface;

/** Who an event addresses (contracts/events.md "Zielgruppe"): operators, customer owners/admins, subscription members who may deploy. */
final readonly class Recipients
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<User> */
    public function of(Event $event): array
    {
        $users = [];
        foreach ($event->getAudiences() as $audience) {
            [$where, $params] = match ($audience) {
                'operator' => ['m.role = :operator', ['operator' => Role::Operator]],
                'customer' => ['IDENTITY(m.customer) = :customer AND m.role IN (:roles)', ['customer' => $event->getCustomerId(), 'roles' => [Role::Owner, Role::Admin]]],
                default => ['IDENTITY(m.subscription) = :subscription AND m.role IN (:roles)', [
                    'subscription' => $event->getSubscriptionId(),
                    'roles' => array_filter(Role::cases(), static fn (Role $r) => Capabilities::granted($r, 'service.deploy') && !$r->isCustomerRole() && $r !== Role::Operator),
                ]],
            };
            if (str_contains($where, ':customer') && $event->getCustomerId() === null || str_contains($where, ':subscription') && $event->getSubscriptionId() === null) {
                continue;
            }
            $query = $this->em->createQuery("SELECT m, u FROM ".Membership::class." m JOIN m.user u WHERE m.status = 'active' AND {$where}");
            foreach ($params as $name => $value) {
                $query->setParameter($name, $value);
            }
            foreach ($query->getResult() as $membership) {
                $users[$membership->getUser()->getId()] = $membership->getUser();
            }
        }

        return array_values($users);
    }

    /** The audience that makes the event visible to the user, or null. */
    public function audienceFor(User $user, Event $event): ?string
    {
        $grants = $user->grants();
        $subscriptionRole = $event->getSubscriptionId() === null ? null : ($grants->subscriptions[$event->getSubscriptionId()] ?? null);
        foreach ($event->getAudiences() as $audience) {
            $sees = match ($audience) {
                'operator' => $grants->operator,
                'customer' => ($grants->customers[$event->getCustomerId()] ?? null) !== null,
                default => $subscriptionRole !== null && Capabilities::granted($subscriptionRole, 'service.deploy'),
            };
            if ($sees) {
                return $audience;
            }
        }

        return null;
    }
}
