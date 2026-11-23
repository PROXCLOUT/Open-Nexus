<?php

declare(strict_types=1);

namespace App\Support;

use App\Audit\Audit;
use App\Entity\Membership;
use App\Entity\Subscription;
use App\Entity\SupportAccess;
use App\Entity\User;
use App\Entity\Wire;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** Support grants and impersonation sessions: who sees which, ending (revoke, deny, end, expire) with audit and customer events, and the expiry sweep. */
final readonly class SupportAccessService
{
    public function __construct(
        private EntityManagerInterface $em,
        private Audit $audit,
        private Events $events,
        private ImpersonationSettings $settings,
    ) {
    }

    /** @return list<SupportAccess> grants of the subscription and the impersonations of its members (newest first) */
    public function visibleIn(Subscription $subscription): array
    {
        $found = $this->em->getRepository(SupportAccess::class)->findBy(['subscription' => $subscription]);
        foreach ($this->em->getRepository(SupportAccess::class)->findBy(['kind' => SupportAccess::IMPERSONATION]) as $impersonation) {
            $impersonation->getTargetUser() !== null && $this->belongsTo($impersonation->getTargetUser(), $subscription) && $found[] = $impersonation;
        }
        usort($found, static fn (SupportAccess $a, SupportAccess $b) => $b->getCreatedAt() <=> $a->getCreatedAt());

        return $found;
    }

    public function belongsTo(User $user, Subscription $subscription): bool
    {
        foreach ($user->getMemberships() as $m) {
            if ($m->isActive() && $m->getRole()->value !== 'operator' && ($m->getSubscription()?->getId() === $subscription->getId() || $m->getCustomer()?->getId() === $subscription->customerId())) {
                return true;
            }
        }

        return false;
    }

    /** The customer and subscription an impersonation is about: the first customer membership of the target @return array{customerId: string|null, subscriptionId: string|null, name: string|null} */
    public function scopeOf(User $target): array
    {
        foreach ($target->getMemberships() as $m) {
            if ($m instanceof Membership && $m->isActive() && $m->getRole()->value !== 'operator') {
                $subscription = $m->getSubscription();
                $customer = $m->getCustomer() ?? $subscription?->getCustomer();

                return ['customerId' => $customer?->getId(), 'subscriptionId' => $subscription?->getId(), 'name' => $customer?->getName()];
            }
        }

        return ['customerId' => null, 'subscriptionId' => null, 'name' => null];
    }

    /**
     * Ends a grant or an impersonation (revoke, deny, end, expire): status, audit, customer notification. A running access ends at once (token and grant stop working).
     *
     * @param string $status revoked | denied | ended | expired
     * @param string $by     user id, or `system` for expiry
     */
    public function end(SupportAccess $access, string $status, string $by): void
    {
        $status === 'expired' ? $access->markExpired() : $access->end($status, $by);
        $this->em->flush();
        $subscription = $access->getSubscription();
        $customerId = $subscription?->customerId();
        $subscriptionId = $subscription?->getId();
        if ($access->isImpersonation()) {
            $scope = $this->scopeOf($access->getTargetUser() ?? $access->getGrantedBy());
            [$customerId, $subscriptionId] = [$scope['customerId'], $scope['subscriptionId']];
            $this->audit->log('support.impersonation.'.$status, [
                'actor' => $by === 'system' ? ['type' => 'system', 'id' => 'system'] : ['type' => 'user', 'id' => $by], 'category' => 'support', 'customer_id' => $customerId, 'subscription_id' => $subscriptionId,
                'resource' => ['type' => 'impersonation', 'id' => $access->getId()], 'metadata' => ['impersonation_id' => $access->getId(), 'mode' => $access->getMode(), 'target_user_id' => $access->getTargetUser()?->getId()],
            ]);
            if ($this->settings->get()['notifyCustomer'] && $customerId !== null) {
                $this->events->publish('support.impersonation_ended', ['target' => $access->getTargetUser()?->getName() ?? '', 'operator' => $access->getOperator()?->getName() ?? '', 'reason' => $status], array_filter(['customerId' => $customerId, 'subscriptionId' => $subscriptionId]));
            }

            return;
        }
        $this->audit->log('support_access.'.($status === 'expired' ? 'expired' : 'revoked'), [
            'actor' => $by === 'system' ? ['type' => 'system', 'id' => 'system'] : ['type' => 'user', 'id' => $by], 'category' => 'support', 'customer_id' => $customerId, 'subscription_id' => $subscriptionId,
            'resource' => ['type' => 'support_access', 'id' => $access->getId()], 'metadata' => ['grant_id' => $access->getId(), 'status' => $status],
        ]);
        $this->events->publish($status === 'expired' ? 'support_access.expired' : 'support_access.revoked', ['scope' => $subscription?->getName() ?? ''], array_filter(['customerId' => $customerId, 'subscriptionId' => $subscriptionId, 'grantId' => $access->getId()]));
    }

    /** Marks everything past its deadline as expired (audit and notification once) @return int number of entries expired */
    public function expireDue(): int
    {
        $count = 0;
        foreach ($this->em->getRepository(SupportAccess::class)->findBy(['status' => 'active']) as $access) {
            if ($access->effectiveStatus() === 'expired') {
                $this->end($access, 'expired', 'system');
                ++$count;
            }
        }

        return $count;
    }

    /** The feature was switched off: running sessions end at once */
    public function endAllImpersonations(string $by): int
    {
        $count = 0;
        foreach ($this->em->getRepository(SupportAccess::class)->findBy(['kind' => SupportAccess::IMPERSONATION]) as $access) {
            if (in_array($access->getStatus(), ['active', 'pending_approval'], true)) {
                $this->end($access, 'revoked', $by);
                ++$count;
            }
        }

        return $count;
    }

    /** @return array<string, mixed> the entry as `Impersonation`, for the operator and the banner */
    public function impersonationView(SupportAccess $access, bool $withRemaining = false): array
    {
        return $access->toImpersonationArray() + ($withRemaining ? ['remainingSeconds' => $access->remainingSeconds()] : []);
    }

    public static function now(): string
    {
        return Wire::iso(new \DateTimeImmutable()) ?? '';
    }
}
