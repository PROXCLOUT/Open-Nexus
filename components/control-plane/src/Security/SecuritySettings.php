<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\Subscription;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Sign-in security of a subscription under the ceiling principle (contracts: `SecuritySettings`): the security tier of the plan sets the
 * limits (minimum MFA requirement, longest session, IP allow list available); a subscription may only be stricter. Also answers, for a user,
 * whether MFA is required, how long a session may last and whether an address may sign in.
 */
final readonly class SecuritySettings
{
    public const MFA_RANK = ['none' => 0, 'admins' => 1, 'all' => 2];
    /** tier => [minimum MFA requirement, longest session in hours, IP allow list available] */
    private const TIERS = [
        'standard' => ['none', 720, false],
        'professional' => ['admins', 168, true],
        'enterprise' => ['all', 24, true],
    ];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return array{minMfaRequirement: string, maxSessionMaxAgeHours: int, ipAllowlistAvailable: bool} */
    public static function limits(string $tier): array
    {
        [$mfa, $hours, $ip] = self::TIERS[$tier] ?? self::TIERS['standard'];

        return ['minMfaRequirement' => $mfa, 'maxSessionMaxAgeHours' => $hours, 'ipAllowlistAvailable' => $ip];
    }

    /** @return array<string, mixed> `SecuritySettings` */
    public function view(Subscription $subscription): array
    {
        $tier = $subscription->getPlan()->getSecurityTier();
        $limits = self::limits($tier);
        $own = $subscription->getSecuritySettings() ?? [];
        $mfa = $own['mfaRequirement'] ?? $limits['minMfaRequirement'];
        self::MFA_RANK[$mfa] >= self::MFA_RANK[$limits['minMfaRequirement']] || $mfa = $limits['minMfaRequirement'];

        return [
            'securityTier' => $tier,
            'mfaRequirement' => $mfa,
            'sessionMaxAgeHours' => min((int) ($own['sessionMaxAgeHours'] ?? $limits['maxSessionMaxAgeHours']), $limits['maxSessionMaxAgeHours']),
            'ipAllowlist' => $limits['ipAllowlistAvailable'] ? array_values($own['ipAllowlist'] ?? []) : [],
            'supportAccessRequiresApproval' => (bool) ($own['supportAccessRequiresApproval'] ?? false),
            'limits' => $limits,
        ];
    }

    /**
     * Validates `SecuritySettingsInput` against the ceiling and stores it.
     *
     * @param list<string> $currentIps the address of the caller: a list that would lock them out is refused
     *
     * @throws ProblemException 409 security.loosening_forbidden, 422 security.tier_required|security.ip_lockout|validation.failed
     */
    public function update(Subscription $subscription, Body $body, string $callerIp, bool $callerIsOperator): array
    {
        $current = $this->view($subscription);
        $limits = $current['limits'];
        $next = array_intersect_key($current, array_flip(['mfaRequirement', 'sessionMaxAgeHours', 'ipAllowlist', 'supportAccessRequiresApproval']));

        if (($mfa = $body->optionalString('mfaRequirement')) !== null) {
            isset(self::MFA_RANK[$mfa]) || throw ProblemException::invalid('mfaRequirement', 'none, admins or all');
            self::MFA_RANK[$mfa] < self::MFA_RANK[$limits['minMfaRequirement']] && throw ProblemException::conflict('security.loosening_forbidden');
            $next['mfaRequirement'] = $mfa;
        }
        if (($hours = $body->optionalInt('sessionMaxAgeHours', 1, 720)) !== null) {
            $hours > $limits['maxSessionMaxAgeHours'] && throw ProblemException::conflict('security.loosening_forbidden');
            $next['sessionMaxAgeHours'] = $hours;
        }
        if ($body->has('ipAllowlist')) {
            $list = $body->optionalList('ipAllowlist', 0, 100) ?? [];
            foreach ($list as $i => $entry) {
                is_string($entry) && self::validNetwork($entry) || throw ProblemException::invalid("ipAllowlist.{$i}", 'IPv4/IPv6 address or CIDR');
            }
            if ($list !== []) {
                $limits['ipAllowlistAvailable'] || throw new ProblemException(422, 'security.tier_required', ['tier' => 'professional']);
                $callerIsOperator || IpUtils::checkIp($callerIp, $list) || throw new ProblemException(422, 'security.ip_lockout');
            }
            $next['ipAllowlist'] = array_values(array_unique($list));
        }
        if (($approval = $body->optionalBool('supportAccessRequiresApproval')) !== null) {
            $next['supportAccessRequiresApproval'] = $approval;
        }
        $subscription->setSecuritySettings($next);

        return $next;
    }

    /** @return array{required: bool, by: string|null} whether MFA is required of the user: by the tier of a subscription or by the subscription itself */
    public function mfaRequirementFor(User $user): array
    {
        $required = false;
        $by = null;
        foreach ($this->subscriptionsOf($user) as [$subscription, $admin]) {
            $settings = $this->view($subscription);
            $applies = $settings['mfaRequirement'] === 'all' || $settings['mfaRequirement'] === 'admins' && $admin;
            if (!$applies) {
                continue;
            }
            $required = true;
            $tierRank = self::MFA_RANK[$settings['limits']['minMfaRequirement']];
            $fromTier = $tierRank >= self::MFA_RANK[$settings['mfaRequirement']];
            $by = $by === 'tier' || $fromTier ? 'tier' : 'subscription';
        }

        return ['required' => $required, 'by' => $by];
    }

    /** The shortest session lifetime any subscription of the user allows, in hours (operators: 24) */
    public function sessionHours(User $user): int
    {
        if ($user->isOperator()) {
            return 24;
        }
        $hours = 720;
        foreach ($this->subscriptionsOf($user) as [$subscription]) {
            $hours = min($hours, $this->view($subscription)['sessionMaxAgeHours']);
        }

        return $hours;
    }

    /** @return bool false when a subscription of the user restricts sign-in to addresses that do not include this one (operators are not restricted) */
    public function ipAllowed(User $user, string $ip): bool
    {
        if ($user->isOperator()) {
            return true;
        }
        foreach ($this->subscriptionsOf($user) as [$subscription]) {
            $list = $this->view($subscription)['ipAllowlist'];
            if ($list !== [] && !IpUtils::checkIp($ip, $list)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{Subscription, bool}> the subscriptions the user belongs to, with whether they are an owner/admin there */
    public function subscriptionsOf(User $user): array
    {
        $found = [];
        foreach ($user->getMemberships() as $membership) {
            if (!$membership->isActive() || $membership->getRole() === Role::Operator) {
                continue;
            }
            $admin = $membership->getRole()->isCustomerRole();
            $subscriptions = $membership->getSubscription() !== null
                ? [$membership->getSubscription()]
                : $this->em->getRepository(Subscription::class)->findBy(['customer' => $membership->getCustomer()]);
            foreach ($subscriptions as $subscription) {
                $found[$subscription->getId()] = [$subscription, $admin || ($found[$subscription->getId()][1] ?? false)];
            }
        }

        return array_values($found);
    }

    private static function validNetwork(string $entry): bool
    {
        [$ip, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $bits === null || ctype_digit($bits) && (int) $bits <= (str_contains($ip, ':') ? 128 : 32);
    }
}
