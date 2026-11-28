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
    public const BUILTIN = ['administrator', 'support', 'technician', 'readonly'];
    public const CONTENT = 'content.access';
    public const MANAGE = 'operator.team.manage';
    /** Delete for good, skipping the retention period: Administrator by default, custom roles on request, never a built-in lower role */
    public const PURGE = 'system.purge';
    /** Break-glass system terminal, root on the host (ADR-0027): Administrator by default, custom roles on request, never a built-in lower role */
    public const SHELL = 'system.shell';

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

    /** @return list<string>|null null = every capability (administrator) */
    public static function builtinCapabilities(string $id): ?array
    {
        $support = array_values(array_diff(self::catalog(), [self::CONTENT, self::MANAGE, self::PURGE, self::SHELL]));

        return match ($id) {
            'support' => $support,
            'technician' => array_values(array_diff($support, self::TECHNICIAN_WITHOUT)),
            'readonly' => array_values(array_filter($support, static fn (string $c) => str_ends_with($c, '.read'))),
            default => null,
        };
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
