<?php

declare(strict_types=1);

namespace App\Integration\ServiceAccount;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\ServiceAccount;
use App\Entity\ServiceAccountToken;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Security\Capabilities;
use App\SecurityOps\Cidr;
use App\Security\Grants;
use App\Security\Role;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/** Service accounts (ADR-0013 no. 6): validation of their definition, the rights they act with, and their tokens (`nxsa_…`, only prefix and SHA-256 stored). */
final readonly class ServiceAccounts
{
    public const PREFIX = 'nxsa_';
    /** Never grantable: managing service accounts, integrations, approvals, audit, support and everything about people's own sign-in */
    public const FORBIDDEN = ['serviceaccount.read', 'serviceaccount.manage', 'integration.manage', 'approval.decide', 'audit.manage', 'system.purge', 'system.shell'];

    public function __construct(private EntityManagerInterface $em, private CacheItemPoolInterface $cache)
    {
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed> columns of `ServiceAccount`
     */
    public function validate(array $b, User $creator): array
    {
        $name = $b['name'] ?? null;
        is_string($name) && mb_strlen(trim($name)) >= 2 && mb_strlen($name) <= 80 || throw ProblemException::invalid('name', 'text of 2-80 characters');
        $description = $b['description'] ?? null;
        $description === null || is_string($description) && mb_strlen($description) <= 500 || throw ProblemException::invalid('description', 'at most 500 characters');
        $caps = $b['capabilities'] ?? null;
        is_array($caps) && $caps !== [] && count($caps) <= 200 || throw ProblemException::invalid('capabilities', 'non-empty list');
        $held = $creator->grants();
        foreach ($caps as $c) {
            if (!is_string($c) || !in_array($c, Capabilities::all(), true) || in_array($c, self::FORBIDDEN, true) || str_starts_with($c, 'support.') || str_starts_with($c, 'operator.') || $c === 'content.access' || str_starts_with($c, 'serviceaccount.') || !$held->has($c)) {
                throw new ProblemException(422, 'serviceaccount.capability_not_allowed', ['capability' => is_string($c) ? $c : '']);
            }
        }
        $scope = is_array($b['scope'] ?? null) ? $b['scope'] : throw ProblemException::invalid('scope', 'required');
        $level = $scope['level'] ?? null;
        in_array($level, ['platform', 'customers', 'subscriptions'], true) || throw ProblemException::invalid('scope.level', 'platform, customers or subscriptions');
        $ids = $scope['ids'] ?? [];
        is_array($ids) && count($ids) <= 100 && array_filter($ids, static fn ($id) => !is_string($id) || $id === '') === [] || throw ProblemException::invalid('scope.ids', 'list of IDs');
        if ($level === 'platform') {
            $ids === [] || throw new ProblemException(422, 'serviceaccount.scope_invalid');
            $held->operator || throw new ProblemException(422, 'serviceaccount.scope_invalid'); // never wider than the creator
        } else {
            $ids !== [] || throw new ProblemException(422, 'serviceaccount.scope_invalid');
            foreach ($ids as $id) {
                $subject = $this->em->find($level === 'customers' ? Customer::class : Subscription::class, $id);
                $subject !== null && $held->canSee($subject) || throw new ProblemException(422, 'serviceaccount.scope_invalid', ['id' => $id]);
            }
        }
        $allow = $b['ipAllowlist'] ?? [];
        is_array($allow) && count($allow) <= 50 || throw ProblemException::invalid('ipAllowlist', 'at most 50 entries');
        foreach ($allow as $cidr) {
            is_string($cidr) && Cidr::normalize($cidr) !== null || throw ProblemException::invalid('ipAllowlist', 'IPv4/IPv6 address or CIDR range');
        }
        $ttl = $b['tokenTtlMax'] ?? 30;
        $rate = $b['rateLimitPerMinute'] ?? 120;
        is_int($ttl) && $ttl >= 1 && $ttl <= 90 || throw ProblemException::invalid('tokenTtlMax', 'integer 1-90');
        is_int($rate) && $rate >= 1 && $rate <= 1200 || throw ProblemException::invalid('rateLimitPerMinute', 'integer 1-1200');

        return [
            'name' => trim($name),
            'description' => $description === null || trim($description) === '' ? null : trim($description),
            'integrationId' => $b['integrationId'] ?? null,
            'capabilities' => array_values(array_unique($caps)),
            'scope' => ['level' => $level, 'ids' => array_values($ids)],
            'ipAllowlist' => array_values(array_map(static fn ($c) => Cidr::normalize($c), $allow)),
            'tokenTtlMax' => $ttl,
            'rateLimitPerMinute' => $rate,
            'enabled' => ($b['enabled'] ?? true) !== false,
        ];
    }

    /** The rights of a request with this account: its capabilities, inside its scope, never more than the creator holds right now */
    public function grants(ServiceAccount $sa, User $creator): Grants
    {
        $base = $creator->grants();
        $allowed = array_values(array_diff($sa->capabilities, self::FORBIDDEN, ['content.access'], array_filter(Capabilities::all(), static fn (string $c) => str_starts_with($c, 'operator.'))));
        $base->operatorCaps === null || $allowed = array_values(array_intersect($allowed, $base->operatorCaps)); // never more than the operator role holds right now
        $ids = (array) ($sa->scope['ids'] ?? []);

        return match ($sa->scope['level'] ?? 'platform') {
            'customers' => new Grants(false, $base->operator ? array_fill_keys($ids, Role::Operator) : array_intersect_key($base->customers, array_flip($ids)), [], $allowed),
            'subscriptions' => new Grants(false, [], $base->operator ? array_fill_keys($ids, Role::Operator) : array_intersect_key($base->subscriptions, array_flip($ids)), $allowed),
            default => new Grants($base->operator, $base->customers, $base->subscriptions, $allowed, operatorCaps: $base->operatorCaps),
        };
    }

    public function ipAllowed(ServiceAccount $sa, string $ip): bool
    {
        return $sa->ipAllowlist === [] || IpUtils::checkIp($ip, $sa->ipAllowlist);
    }

    /** Counts a call of a token; false when it is over the limit of its account (per minute) */
    public function rate(ServiceAccount $sa, ServiceAccountToken $token): bool
    {
        $item = $this->cache->getItem('sa_rate_'.$token->id.'_'.intdiv(time(), 60));
        $count = $item->isHit() ? (int) $item->get() : 0;
        if ($count >= $sa->rateLimitPerMinute) {
            return false;
        }
        $this->cache->save($item->set($count + 1)->expiresAfter(120));

        return true;
    }

    /** @return array{token: string, row: ServiceAccountToken} the value is shown once and never stored */
    public function issue(ServiceAccount $sa, string $name, int $days, ?int $reminderDays): array
    {
        $token = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = new \DateTimeImmutable("+{$days} days");
        $reminder = $reminderDays ?? 7;
        $row = new ServiceAccountToken($sa->id, $name, substr($token, 0, 9), hash('sha256', $token), $expires, $expires->modify("-{$reminder} days"));
        $this->em->persist($row);
        $this->em->flush();

        return ['token' => $token, 'row' => $row];
    }

    public function findToken(string $raw): ?ServiceAccountToken
    {
        return str_starts_with($raw, self::PREFIX) ? $this->em->getRepository(ServiceAccountToken::class)->findOneBy(['tokenHash' => hash('sha256', $raw)]) : null;
    }

    /** @return array<string, mixed> */
    public function view(ServiceAccount $sa): array
    {
        $active = array_filter($this->em->getRepository(ServiceAccountToken::class)->findBy(['serviceAccountId' => $sa->id]), static fn (ServiceAccountToken $t) => $t->status() === 'active');

        return [
            'id' => $sa->id, 'name' => $sa->name, 'description' => $sa->description, 'integrationId' => $sa->integrationId, 'capabilities' => $sa->capabilities,
            'scope' => $sa->scope, 'ipAllowlist' => $sa->ipAllowlist, 'tokenTtlMax' => $sa->tokenTtlMax, 'rateLimitPerMinute' => $sa->rateLimitPerMinute, 'enabled' => $sa->enabled,
            'activeTokens' => count($active), 'lastUsedAt' => Wire::iso($sa->lastUsedAt), 'createdBy' => $sa->createdBy, 'createdAt' => Wire::iso($sa->createdAt), 'updatedAt' => Wire::iso($sa->updatedAt),
        ];
    }

    /** @return array<string, mixed> */
    public function tokenView(ServiceAccountToken $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'prefix' => $t->prefix, 'status' => $t->status(), 'createdAt' => Wire::iso($t->createdAt), 'expiresAt' => Wire::iso($t->expiresAt),
            'rotationReminderAt' => Wire::iso($t->rotationReminderAt), 'lastUsedAt' => Wire::iso($t->lastUsedAt), 'lastUsedIp' => $t->lastUsedIp,
        ];
    }
}
