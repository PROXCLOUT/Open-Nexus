<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

/**
 * SPF of a mail domain that may also send through a relay (Mailjet, Brevo, …): the existing record is MERGED, never replaced by a second one.
 * Existing mechanisms (e.g. `include:spf.mailjet.com`) stay; `mx` and the server addresses are added when the server itself sends; the relay's include is added
 * when a relay is configured. At most 10 DNS lookups (RFC 7208: include, a, mx, ptr, exists, redirect count; ip4/ip6/all do not).
 */
final class MailSpf
{
    /** Relay host name suffix => SPF include of that provider */
    private const RELAYS = [
        'mailjet.com' => 'include:spf.mailjet.com',
        'brevo.com' => 'include:spf.brevo.com',
        'sendinblue.com' => 'include:spf.brevo.com',
        'sendgrid.net' => 'include:sendgrid.net',
        'mailgun.org' => 'include:mailgun.org',
        'amazonaws.com' => 'include:amazonses.com',
        'postmarkapp.com' => 'include:spf.mtasv.net',
    ];
    public const MAX_LOOKUPS = 10;

    /** The SPF include of the relay provider for a relay host (`in-v3.mailjet.com` → `include:spf.mailjet.com`), `null` when unknown */
    public static function relayInclude(?string $host): ?string
    {
        $host = strtolower(trim((string) $host));
        foreach (self::RELAYS as $suffix => $include) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return $include;
            }
        }

        return null;
    }

    /**
     * @param string|null  $existing  the SPF record found (`v=spf1 …`) or null
     * @param list<string> $wanted    mechanisms to add when missing (`mx`, `ip4:…`, `include:…`)
     *
     * @return array{value: string, lookups: int, tooMany: bool, merged: bool} `merged`: an existing record was taken into account
     */
    public static function merge(?string $existing, array $wanted): array
    {
        $tokens = [];
        $all = '~all';
        if ($existing !== null && preg_match('/^v=spf1(\s|$)/i', trim($existing)) === 1) {
            foreach (preg_split('/\s+/', trim($existing)) ?: [] as $i => $token) {
                if ($i === 0 || $token === '') {
                    continue;
                }
                if (preg_match('/^[+\-~?]?all$/i', $token) === 1) {
                    $all = strtolower($token);
                    continue;
                }
                $tokens[] = $token;
            }
        }
        $merged = $existing !== null && $tokens !== [];
        foreach ($wanted as $w) {
            $has = false;
            foreach ($tokens as $t) {
                $has = $has || strtolower(ltrim($t, '+')) === strtolower($w);
            }
            if (!$has && (self::lookups([...$tokens, $w]) <= self::MAX_LOOKUPS || !self::counts($w))) {
                $tokens[] = $w;
            }
        }
        $lookups = self::lookups($tokens);

        return ['value' => implode(' ', ['v=spf1', ...$tokens, $all]), 'lookups' => $lookups, 'tooMany' => $lookups > self::MAX_LOOKUPS, 'merged' => $merged];
    }

    /** Does the record allow sending through one of the wanted mechanisms (or any include when the relay is the sender)? */
    public static function allows(?string $spf, bool $serverSends, ?string $relayInclude): bool
    {
        if ($spf === null) {
            return false;
        }
        $has = static fn (string $needle): bool => preg_match('/(^|\s)[+]?'.preg_quote($needle, '/').'(\s|$)/i', $spf) === 1;
        $server = $has('mx') || preg_match('/(^|\s)ip[46]:/i', $spf) === 1;

        return ($serverSends && $server) || ($relayInclude !== null && $has($relayInclude)) || (!$serverSends && $relayInclude === null && $server);
    }

    private static function counts(string $token): bool
    {
        return preg_match('/^[+\-~?]?(include:|a(:|\/|$)|mx(:|\/|$)|ptr|exists:|redirect=)/i', $token) === 1;
    }

    /** @param list<string> $tokens */
    private static function lookups(array $tokens): int
    {
        return count(array_filter($tokens, self::counts(...)));
    }
}
