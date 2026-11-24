<?php

declare(strict_types=1);

namespace App\Notification;

use App\Api\ProblemException;

/**
 * Per-user delivery preferences; stored as JSON on the user. See contracts/openapi.yaml NotificationSettings:
 * e-mail threshold, quiet hours, the channel matrix (category x panel/e-mail/webhook) and the digest.
 *
 * @phpstan-type Settings array{email: array{enabled: bool, minSeverity: string}, quietHours: array{start: string, end: string, timezone: string}|null, channels: array<string, array{panel: bool, email: bool, webhook: bool}>, digest: array{frequency: string, at: string, weekday: int}}
 */
final class NotificationSettings
{
    public const SEVERITIES = ['info' => 0, 'warning' => 1, 'critical' => 2];
    public const DIGESTS = ['off', 'daily', 'weekly'];

    /** @return Settings */
    public static function defaults(): array
    {
        return [
            'email' => ['enabled' => true, 'minSeverity' => 'warning'],
            'quietHours' => null,
            'channels' => array_fill_keys(NotificationCategories::ALL, ['panel' => true, 'email' => true, 'webhook' => true]),
            'digest' => ['frequency' => 'off', 'at' => '08:00', 'weekday' => 1],
        ];
    }

    /**
     * @param array<string, mixed>|null $stored
     *
     * @return Settings
     */
    public static function from(?array $stored): array
    {
        $stored ??= [];
        $defaults = self::defaults();
        $channels = [];
        foreach (NotificationCategories::ALL as $category) {
            foreach (NotificationCategories::CHANNELS as $channel) {
                $channels[$category][$channel] = (bool) ($stored['channels'][$category][$channel] ?? true);
            }
        }
        $digest = $stored['digest'] ?? [];

        return [
            'email' => [
                'enabled' => (bool) ($stored['email']['enabled'] ?? $defaults['email']['enabled']),
                'minSeverity' => isset(self::SEVERITIES[$stored['email']['minSeverity'] ?? '']) ? $stored['email']['minSeverity'] : $defaults['email']['minSeverity'],
            ],
            'quietHours' => $stored['quietHours'] ?? null,
            'channels' => $channels,
            'digest' => [
                'frequency' => in_array($digest['frequency'] ?? null, self::DIGESTS, true) ? $digest['frequency'] : 'off',
                'at' => is_string($digest['at'] ?? null) ? $digest['at'] : '08:00',
                'weekday' => is_int($digest['weekday'] ?? null) ? $digest['weekday'] : 1,
            ],
        ];
    }

    /** Whether `$channel` is on for the event family (critical events always show in the panel) */
    public static function wants(array $settings, string $category, string $channel, string $severity = 'info'): bool
    {
        return ($channel === 'panel' && $severity === 'critical') || ($settings['channels'][$category][$channel] ?? true);
    }

    /**
     * @param array<string, mixed> $input request body
     *
     * @return Settings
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

        $channels = $input['channels'] ?? [];
        is_array($channels) || throw ProblemException::invalid('channels', 'object');
        foreach ($channels as $category => $flags) {
            in_array($category, NotificationCategories::ALL, true) || throw ProblemException::invalid("channels.{$category}", 'unknown category');
            is_array($flags) || throw ProblemException::invalid("channels.{$category}", 'object');
            foreach ($flags as $channel => $on) {
                in_array($channel, NotificationCategories::CHANNELS, true) && is_bool($on) || throw ProblemException::invalid("channels.{$category}.{$channel}", 'boolean channel');
            }
        }
        $digest = $input['digest'] ?? ['frequency' => 'off'];
        is_array($digest) && in_array($digest['frequency'] ?? null, self::DIGESTS, true) || throw ProblemException::invalid('digest.frequency', 'one of: '.implode(', ', self::DIGESTS));
        isset($digest['at']) && (!is_string($digest['at']) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $digest['at'])) && throw ProblemException::invalid('digest.at', 'HH:MM');
        isset($digest['weekday']) && (!is_int($digest['weekday']) || $digest['weekday'] < 1 || $digest['weekday'] > 7) && throw ProblemException::invalid('digest.weekday', '1..7');

        return self::from(['email' => ['enabled' => $email['enabled'], 'minSeverity' => $email['minSeverity']], 'quietHours' => $quiet, 'channels' => $channels, 'digest' => $digest]);
    }
}
