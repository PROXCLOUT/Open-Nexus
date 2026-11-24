<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Readable random labels for temporary addresses: `<adjective>-<animal>-<4 hex>`, e.g. `blue-fox-4f2a`: English words,
 * lower case, ONE DNS label (Cloudflare Universal SSL and a single wildcard only cover one level), at most 40 characters.
 * The caller checks for collisions (`unique`).
 */
final class NameGenerator
{
    public const MAX_LENGTH = 40;
    public const PATTERN = '/^[a-z][a-z0-9-]*$/';
    /** Names nobody may take as a label: they look official or collide with infrastructure */
    public const RESERVED = [
        'www', 'mail', 'smtp', 'imap', 'pop', 'pop3', 'ftp', 'sftp', 'ssh', 'ns', 'ns1', 'ns2', 'dns', 'mx', 'admin', 'administrator', 'panel', 'api',
        'app', 'apps', 'root', 'support', 'help', 'status', 'login', 'auth', 'account', 'accounts', 'billing', 'secure', 'cdn', 'edge', 'webmail',
        'autoconfig', 'autodiscover', 'localhost', 'nexus', 'opennexus', 'dashboard', 'console', 'portal', 'staging', 'test', 'dev',
    ];

    private const ADJECTIVES = [
        'amber', 'ancient', 'bold', 'brave', 'bright', 'calm', 'clever', 'cosmic', 'crisp', 'curious', 'daring', 'eager', 'fancy', 'fast',
        'fierce', 'gentle', 'golden', 'happy', 'hidden', 'jolly', 'keen', 'lively', 'lucky', 'mellow', 'mighty', 'misty', 'noble', 'nimble',
        'proud', 'quick', 'quiet', 'rapid', 'rustic', 'shiny', 'silent', 'sleepy', 'smart', 'snowy', 'solar', 'stormy', 'sunny', 'swift',
        'tidy', 'tiny', 'vivid', 'warm', 'wild', 'wise', 'witty', 'zesty', 'blue', 'green', 'red', 'silver', 'violet', 'coral', 'velvet',
    ];
    private const ANIMALS = [
        'badger', 'bear', 'beaver', 'bison', 'camel', 'cat', 'cobra', 'crane', 'crow', 'deer', 'dolphin', 'dove', 'eagle', 'falcon', 'ferret',
        'finch', 'fox', 'frog', 'gecko', 'goat', 'hare', 'hawk', 'heron', 'horse', 'ibis', 'jaguar', 'koala', 'lark', 'lemur', 'lion', 'lynx',
        'mole', 'moose', 'newt', 'otter', 'owl', 'panda', 'parrot', 'pelican', 'puffin', 'quail', 'rabbit', 'raven', 'robin', 'seal', 'shark',
        'sparrow', 'squid', 'stork', 'swan', 'tiger', 'toad', 'turtle', 'walrus', 'whale', 'wolf', 'wombat', 'yak', 'zebra',
    ];

    /** A candidate label; random, not yet checked against what exists. */
    public static function generate(): string
    {
        return self::ADJECTIVES[random_int(0, count(self::ADJECTIVES) - 1)].'-'.self::ANIMALS[random_int(0, count(self::ANIMALS) - 1)].'-'.bin2hex(random_bytes(2));
    }

    public static function isReserved(string $label): bool
    {
        return in_array($label, self::RESERVED, true);
    }

    /** Syntax of a label a user chose: one DNS label, lower case letters, digits and hyphens, starts with a letter, no trailing or double hyphen */
    public static function isValid(string $label): bool
    {
        return strlen($label) >= 3 && strlen($label) <= self::MAX_LENGTH && preg_match(self::PATTERN, $label) === 1 && !str_ends_with($label, '-') && !str_contains($label, '--');
    }

    /**
     * @param \Closure(string): bool $isFree whether the label is still unused
     *
     * @return string a free, valid, not reserved label
     *
     * @throws \RuntimeException after 20 collisions in a row (practically never)
     */
    public static function unique(\Closure $isFree): string
    {
        for ($i = 0; $i < 20; ++$i) {
            $label = self::generate();
            if (!self::isReserved($label) && $isFree($label)) {
                return $label;
            }
        }

        throw new \RuntimeException('no free name');
    }
}
