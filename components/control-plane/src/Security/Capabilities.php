<?php

declare(strict_types=1);

namespace App\Security;

/**
 * The ONE capability map: which role holds which capability (docs/architecture/control-plane.md).
 * Every `x-capability` of contracts/openapi.yaml must exist here (tests/Contract checks it).
 *
 * Letters: o operator, O owner, A admin, D developer, E editor, R readonly.
 */
final class Capabilities
{
    /** Not capabilities of a role: any signed-in user, no login (signature or one-time token), AI key */
    public const META = ['authenticated', 'public', 'ai-key'];

    private const MATRIX = [
        'customer.create' => 'o',
        'customer.suspend' => 'o',
        'customer.delete' => 'o',
        'customer.read' => 'oOA',
        'customer.update' => 'oOA',
        'customer.users.manage' => 'oOA',
        'serviceplan.read' => 'oOA',
        'serviceplan.manage' => 'o',
        'subscription.read' => 'oOADER',
        'subscription.create' => 'oOA',
        'subscription.update' => 'oOA',
        'subscription.members.manage' => 'oOA',
        'subscription.delete' => 'oO',
        'subscription.limits' => 'o',
        'subscription.suspend' => 'o',
        'service.read' => 'oOADER',
        'domain.read' => 'oOADER',
        'backup.read' => 'oOADER',
        'automation.read' => 'oOADER',
        'help.read' => 'oOADER',
        'help.create' => 'oOADER',
        'service.logs' => 'oOADE',
        'service.control' => 'oOADE',
        'service.deploy' => 'oOADE',
        'service.manage' => 'oOAD',
        'service.env.read' => 'oOAD',
        'service.env.write' => 'oOAD',
        'domain.manage' => 'oOAD',
        'backup.manage' => 'oOAD',
        'automation.manage' => 'oOAD',
        'approval.decide' => 'oOAD',
        'webhook.manage' => 'oOAD',
        'automation.platform' => 'o',
        'help.manage' => 'o',
        'ai.use' => 'oOADE',
        'ai.usage.read' => 'oOADE',
        'ai.keys.manage' => 'oOAD',
        'ai.consent' => 'oOA',
        'ai.manage' => 'o',
        'ai.assign' => 'o',
        'system.read' => 'o',
        'system.update' => 'o',
        'node.manage' => 'o',
    ];

    public static function exists(string $capability): bool
    {
        return isset(self::MATRIX[$capability]) || in_array($capability, self::META, true);
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::MATRIX);
    }

    public static function granted(Role $role, string $capability): bool
    {
        return str_contains(self::MATRIX[$capability] ?? '', $role->letter());
    }

    /** @return list<string> */
    public static function forRole(Role $role): array
    {
        return array_values(array_filter(self::all(), static fn (string $c) => self::granted($role, $c)));
    }
}
