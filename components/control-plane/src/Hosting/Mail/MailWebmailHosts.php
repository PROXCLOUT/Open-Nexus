<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Webmail address of the operator (`settings.mail.webmail.url`): a fixed hostname (`webmail.example.com`) or a pattern with the token `<DOMAIN>`
 * (`webmail.<DOMAIN>`), which resolves per mail domain (`webmail.pipercode.dev`). Only the documented token is accepted; resolving happens here,
 * nexusd only ever sees finished hostnames (`mail.webmail.set`: `hostname` for a fixed one, `hostnames` for the resolved list).
 */
final readonly class MailWebmailHosts
{
    public const TOKEN = '<domain>';
    public const MAX_HOSTS = 50;
    private const LABEL = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';

    public function __construct(private EntityManagerInterface $em, private Platform $platform, private MailPlatformSettings $settings)
    {
    }

    /** Normalizes input (trim, lower case, no trailing dot) and checks it; null when it is neither a hostname nor a valid pattern */
    public static function normalize(string $input): ?string
    {
        $v = strtolower(rtrim(trim($input), '.'));
        if (self::isPattern($v)) {
            return strlen($v) - strlen(self::TOKEN) <= 190 ? $v : null; // leaves room for a domain behind the token
        }

        return strlen($v) <= 253 && preg_match('/^'.self::LABEL.'(\.'.self::LABEL.')+$/', $v) === 1 ? $v : null;
    }

    /** `<label>.…<label>.<domain>`: at least one label in front, so the pattern can never be the customer's own domain */
    public static function isPattern(string $v): bool
    {
        return preg_match('/^('.self::LABEL.'\.)+'.preg_quote(self::TOKEN, '/').'$/', $v) === 1;
    }

    public static function resolve(string $pattern, string $domain): ?string
    {
        $host = str_replace(self::TOKEN, $domain, $pattern);

        return strlen($host) <= 253 ? $host : null;
    }

    /** Webmail host for one mail domain (null: no address set, the fallback `/webmail/<token>/` applies) */
    public function hostFor(?string $url, MailDomain|string $domain): ?string
    {
        if ($url === null) {
            return null;
        }

        return self::isPattern($url) ? self::resolve($url, is_string($domain) ? $domain : $domain->getDomain()) : $url;
    }

    /** @return list<string> every hostname the setting resolves to for the active domains of a server (sorted, unique, capped) */
    public function hostnames(?string $url, ?MailServer $server = null): array
    {
        if ($url === null) {
            return [];
        }
        if (!self::isPattern($url)) {
            return [$url];
        }
        $hosts = [];
        foreach ($this->em->getRepository(MailDomain::class)->findBy(['status' => ['active', 'degraded']]) as $d) {
            ($server === null || $d->getServer()->getId() === $server->getId()) && ($h = self::resolve($url, $d->getDomain())) !== null && $hosts[$h] = true;
        }
        $hosts = array_keys($hosts);
        sort($hosts);

        return array_slice($hosts, 0, self::MAX_HOSTS);
    }

    /** @param array<string, mixed> $w the `webmail` part of the settings @return array<string, mixed> arguments of `mail.webmail.set` */
    public function args(array $w, MailServer $server): array
    {
        $pattern = $w['url'] !== null && self::isPattern($w['url']);
        $args = [
            'enabled' => $w['enabled'], 'hostname' => $pattern ? null : $w['url'], 'calendar' => $w['calendarEnabled'], 'contacts' => $w['contactsEnabled'],
            'productName' => $w['productName'], 'logoUrl' => $w['logoUrl'],
        ];
        $pattern && $args['hostnames'] = $this->hostnames($w['url'], $server);

        return $args;
    }

    /** Pushes the webmail settings to one mail cell (no-op for external or offline servers) */
    public function push(MailServer $server): void
    {
        if ($server->isExternal() || !in_array($server->getStatus(), ['online', 'degraded'], true)) {
            return;
        }
        $w = $this->settings->get()['webmail'];
        HostingErrors::guard(fn () => $this->platform->call($this->platform->node($server->getNodeId()), 'mail.webmail.set', $this->args($w, $server)));
    }

    /** After a domain went live or was removed: a pattern address needs the new host route (only while webmail is on and a pattern is set) */
    public function refresh(MailServer $server): void
    {
        $w = $this->settings->get()['webmail'];
        $w['enabled'] && $w['url'] !== null && self::isPattern($w['url']) && $this->push($server);
    }
}
