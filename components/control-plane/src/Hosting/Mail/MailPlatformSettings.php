<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\System\Settings;

/** Global mail settings (`SettingsMailHosting`, stored as `mail.hosting`): defaults filled in, the rest validated by the controller. */
final readonly class MailPlatformSettings
{
    private const KEY = 'mail.hosting';
    public const DEFAULTS = [
        'defaultServerId' => null,
        'defaultQuotaMB' => 1024,
        'defaultSendLimitPerHour' => 200,
        'maxMessageSizeMB' => 25,
        'greylisting' => false,
        'dmarcDefaultPolicy' => 'none',
        'autoconfigEnabled' => true,
        'spam' => ['defaultLevel' => 'balanced', 'defaultAction' => 'junk_folder', 'quarantineRetentionDays' => 14],
        'antivirus' => ['enabled' => true, 'action' => 'quarantine', 'lockedForCustomers' => true],
        'webmail' => ['enabled' => false, 'url' => null, 'calendarEnabled' => true, 'contactsEnabled' => true, 'productName' => 'Webmail', 'logoUrl' => null],
    ];
    /** Pinned in the platform image table (ADR-0020); shown read-only */
    public const ROUNDCUBE_VERSION = '1.6.9';

    public function __construct(private Settings $settings)
    {
    }

    /** @return array<string, mixed> with `version` */
    public function get(): array
    {
        $stored = $this->settings->getJson(self::KEY) ?? [];
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $stored)) {
                continue;
            }
            $out[$key] = is_array($default) ? array_replace($default, array_intersect_key((array) $stored[$key], $default)) : $stored[$key];
        }
        $out['version'] = (int) ($stored['version'] ?? 0);

        return $out;
    }

    /** @param array<string, mixed> $values complete settings; the version is raised by one */
    public function save(array $values): array
    {
        $values['version'] = (int) ($values['version'] ?? 0) + 1;
        $this->settings->setJson(self::KEY, $values);

        return $this->get();
    }

    public function antivirusLocked(): bool
    {
        $av = $this->get()['antivirus'];

        return $av['enabled'] && $av['lockedForCustomers'];
    }

    /** Result of the last push of the webmail settings to the mail cells (`mail.webmail.set`): false while the cell does not run what is wanted */
    public function webmailApplied(): bool
    {
        return ($this->settings->getJson(self::KEY.'.webmail_apply')['ok'] ?? true) === true;
    }

    public function setWebmailApplied(bool $ok): void
    {
        $this->settings->setJson(self::KEY.'.webmail_apply', ['ok' => $ok, 'at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    public function webmailEnabled(): bool
    {
        return $this->get()['webmail']['enabled'] === true;
    }
}
