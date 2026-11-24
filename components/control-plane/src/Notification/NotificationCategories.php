<?php

declare(strict_types=1);

namespace App\Notification;

/** Families of events for the preference matrix (`NotificationCategory` of the contract), derived from the event key prefix (contracts/events.md). */
final class NotificationCategories
{
    public const ALL = ['security', 'monitoring', 'updates', 'backups', 'services', 'account'];
    public const CHANNELS = ['panel', 'email', 'webhook'];

    /** key prefix (before the first dot) => category */
    private const PREFIX = [
        'security' => 'security', 'waf' => 'security', 'intrusion' => 'security', 'malware' => 'security', 'quarantine' => 'security', 'finding' => 'security',
        'vulnerability' => 'security', 'support_access' => 'security', 'terminal' => 'security', 'ssh' => 'security', 'audit' => 'security',
        'alert' => 'monitoring', 'monitor' => 'monitoring', 'capacity' => 'monitoring', 'node' => 'monitoring',
        'update' => 'updates', 'software' => 'updates', 'package' => 'updates', 'extension' => 'updates', 'store' => 'updates',
        'backup' => 'backups', 'backup_target' => 'backups',
        'service' => 'services', 'project' => 'services', 'environment' => 'services', 'domain' => 'services', 'dns' => 'services', 'certificate' => 'services',
        'server_domain' => 'services', 'ingress' => 'services', 'mail' => 'services', 'wordpress' => 'services', 'integration' => 'services',
    ];

    public static function of(string $eventKey): string
    {
        $prefix = explode('.', $eventKey, 2)[0];

        return self::PREFIX[$prefix] ?? 'account';
    }
}
