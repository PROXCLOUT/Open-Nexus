<?php

declare(strict_types=1);

namespace App\Security;

/** Single source of truth: which role may do what. */
final class Capabilities
{
    private const READ = ['project.read', 'site.read', 'snapshot.read', 'help.request'];
    private const WRITE = ['site.write', 'site.deploy', 'site.logs', 'snapshot.create', 'domain.manage'];
    private const ADMIN = ['site.delete', 'snapshot.restore', 'project.manage'];

    /** Platform-wide, granted by a membership without project */
    public const PLATFORM = ['system.read', 'system.update'];

    /** @return list<string> */
    public static function forRole(Role $role): array
    {
        return match ($role) {
            Role::Owner => [...self::READ, ...self::WRITE, ...self::ADMIN, 'project.delete'],
            Role::Admin => [...self::READ, ...self::WRITE, ...self::ADMIN],
            Role::Developer => [...self::READ, ...self::WRITE],
            Role::Editor => [...self::READ, 'snapshot.create'],
            Role::Readonly => self::READ,
            Role::Operator => self::PLATFORM,
        };
    }

    public static function isKnown(string $capability): bool
    {
        foreach (Role::cases() as $role) {
            if (in_array($capability, self::forRole($role), true)) {
                return true;
            }
        }

        return false;
    }
}
