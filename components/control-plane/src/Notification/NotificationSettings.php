<?php

declare(strict_types=1);

namespace App\Notification;

use App\Api\ProblemException;

/** Per-user delivery preferences; stored as JSON on the user. See contracts/openapi.yaml NotificationSettings */
final class NotificationSettings
{
    public const SEVERITIES = ['info' => 0, 'warning' => 1, 'critical' => 2];

    /** @return array{email: array{enabled: bool, minSeverity: string}, quietHours: array{start: string, end: string, timezone: string}|null} */
    public static function defaults(): array
    {
        return ['email' => ['enabled' => true, 'minSeverity' => 'warning'], 'quietHours' => null];
    }

    /**
     * @param array<string, mixed>|null $stored
     *
     * @return array{email: array{enabled: bool, minSeverity: string}, quietHours: array{start: string, end: string, timezone: string}|null}
     */
    public static function from(?array $stored): array
    {
        $stored ??= [];
        $defaults = self::defaults();

        return [
            'email' => [
                'enabled' => (bool) ($stored['email']['enabled'] ?? $defaults['email']['enabled']),
                'minSeverity' => isset(self::SEVERITIES[$stored['email']['minSeverity'] ?? '']) ? $stored['email']['minSeverity'] : $defaults['email']['minSeverity'],
            ],
            'quietHours' => $stored['quietHours'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $input request body
     *
     * @return array{email: array{enabled: bool, minSeverity: string}, quietHours: array{start: string, end: string, timezone: string}|null}
     */
    public static function validate(array $input): array
    {
        $email = $input['email'] ?? null;
        if (!is_array($email) || !is_bool($email['enabled'] ?? null)) {
            throw ProblemException::invalid('email.enabled', 'boolean');
        }
        if (!is_string($email['minSeverity'] ?? null) || !isset(self::SEVERITIES[$email['minSeverity']])) {
            throw ProblemException::invalid('email.minSeverity', 'one of: '.implode(', ', array_keys(self::SEVERITIES)));
        }
        $quiet = $input['quietHours'] ?? null;
        if ($quiet !== null) {
            if (!is_array($quiet)) {
                throw ProblemException::invalid('quietHours', 'object or null');
            }
            foreach (['start', 'end'] as $field) {
                if (!is_string($quiet[$field] ?? null) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $quiet[$field])) {
                    throw ProblemException::invalid('quietHours.'.$field, 'HH:MM');
                }
            }
            if (!is_string($quiet['timezone'] ?? null) || !in_array($quiet['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                throw ProblemException::invalid('quietHours.timezone', 'IANA timezone');
            }
            $quiet = ['start' => $quiet['start'], 'end' => $quiet['end'], 'timezone' => $quiet['timezone']];
        }

        return ['email' => ['enabled' => $email['enabled'], 'minSeverity' => $email['minSeverity']], 'quietHours' => $quiet];
    }
}
