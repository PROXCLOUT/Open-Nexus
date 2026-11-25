<?php

declare(strict_types=1);

namespace App\Hosting;

/**
 * The pinned image of every platform cell (`platform.cell.ensure` needs `image.digest`, nexusd checks it against the signed store entry).
 * Development defaults: the real digests come with the signed store feed, which is not part of this stage.
 */
final class PlatformImages
{
    public const ROLES = ['edge', 'dns', 'mail', 'ssh', 'scan', 'panel'];

    /** @return array{version: string, image: array{digest: string}} */
    public static function for(string $role): array
    {
        in_array($role, self::ROLES, true) || throw new \InvalidArgumentException("Unknown platform role {$role}");

        return ['version' => '1.0.0', 'image' => ['digest' => 'sha256:'.hash('sha256', 'opennexus-platform-'.$role.'-1.0.0')]];
    }
}
