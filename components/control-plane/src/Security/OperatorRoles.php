<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\OperatorRole;

/**
 * Operator roles (ADR-0021). Built-in: `administrator` (every capability, including `content.access`), `support` (everything except
 * customer content without a grant and team management; today's behaviour), `technician` (operations, no customers, billing, platform settings),
 * `readonly` (read capabilities only). Custom roles are a checklist of the catalog (`OperatorRole`).
 */
final class OperatorRoles
{
    /** The roles whose permissions an administrator may adjust; `administrator` always holds everything (no lock-out), custom roles are frozen legacy */
    public const ADJUSTABLE = ['support', 'technician', 'readonly'];
    /** Never part of an adjustable role: only the administrator holds them */
    public const ADMIN_ONLY = ['content.access', 'operator.team.manage', 'system.purge', 'stack.manage']; // stack.manage: own containers with their own images and builds (ADR-0030, only owner/admin of the operator organisation)

    /** @var array<string, list<string>> stored adjustments per fixed role (set per request from the settings, see `OperatorRoleSettings`) */
    private static array $adjusted = [];
    /** @var (\Closure(): array<string, list<string>>)|null loads the adjustments on first use (a request that never checks a role, e.g. the health probe, never touches the database) */
    private static ?\Closure $loader = null;

    public const BUILTIN = ['administrator', 'support', 'technician', 'readonly'];
    public const CONTENT = 'content.access';
    public const MANAGE = 'operator.team.manage';
    /** Delete for good, skipping the retention period: Administrator by default, custom roles on request, never a built-in lower role */
    public const PURGE = 'system.purge';

    /** Taken away from `technician` on top of the `support` set */
    private const TECHNICIAN_WITHOUT = [
        'billing.manage', 'customer.notes.manage', 'customer.create', 'customer.delete', 'customer.suspend', 'settings.manage', 'serviceplan.manage',
        'support.impersonate', 'support.impersonate.act', 'serviceaccount.manage', 'integration.manage', 'subscription.limits', 'subscription.suspend',
    ];

    /**
     * The catalog: every capability an operator holds as `o` (the capability matrix is the single source).
     *
     * @return list<string>
     */
    public static function catalog(): array
    {
        return Capabilities::forRole(Role::Operator);
    }

    public static function isBuiltin(string $id): bool
    {
        return in_array($id, self::BUILTIN, true);
    }

    /** @param array<string, list<string>> $adjusted */
    public static function useAdjusted(array $adjusted): void
    {
        self::$loader = null;
        self::$adjusted = array_intersect_key($adjusted, array_flip(self::ADJUSTABLE));
    }

    /** @param \Closure(): array<string, list<string>> $loader called once, the first time a role's permissions are needed */
    public static function useAdjustedLoader(\Closure $loader): void
    {
        self::$adjusted = [];
        self::$loader = $loader;
    }

    /** @return list<string>|null null = every capability (administrator); the shipped permissions of the role, without the operator's adjustments */
    public static function defaultCapabilities(string $id): ?array
    {
        $support = array_values(array_diff(self::catalog(), self::ADMIN_ONLY));

        return match ($id) {
            'support' => $support,
            'technician' => array_values(array_diff($support, self::TECHNICIAN_WITHOUT)),
            'readonly' => array_values(array_filter($support, static fn (string $c) => str_ends_with($c, '.read'))),
            default => null,
        };
    }

    /** @return list<string>|null null = every capability (administrator); adjusted permissions replace the defaults of `support`, `technician` and `readonly` */
    public static function builtinCapabilities(string $id): ?array
    {
        if (self::$loader !== null) {
            self::useAdjusted((self::$loader)());
        }
        if (isset(self::$adjusted[$id])) {
            return array_values(array_intersect(self::catalog(), self::$adjusted[$id], ...[array_values(array_diff(self::catalog(), self::ADMIN_ONLY))]));
        }

        return self::defaultCapabilities($id);
    }

    /** @return list<string>|null null = every capability; `$key` is the stored `operator_role` of the membership */
    public static function capabilitiesOf(string $key, ?OperatorRole $custom): ?array
    {
        if ($key === 'custom') {
            // a custom role without its row is treated like the least privilege, never like an administrator
            return $custom === null ? [] : array_values(array_intersect($custom->getCapabilities(), self::catalog()));
        }

        return self::isBuiltin($key) ? self::builtinCapabilities($key) : [];
    }

    /** @return array{area: string, action: string} the area (first segment) and the action (rest) of a capability */
    public static function split(string $capability): array
    {
        [$area, $action] = array_pad(explode('.', $capability, 2), 2, '');

        return ['area' => $area, 'action' => $action];
    }
}
