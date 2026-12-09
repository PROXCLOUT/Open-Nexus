<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One key per purpose (HP-07) instead of one `APP_SECRET` for everything.
 *
 * With `NEXUS_KEYRING_DIR` set, each purpose has a file `<purpose>.keys` there: one line per key, `<kid> <base64 of 32 random bytes>`, the first line is the
 * active key, the others stay for reading (rotation without data loss). The files are readable by their owner only (checked: a group- or
 * world-readable file is refused, never used; in p-panel they live read-only on the host, `install-panel.sh keygen|rotate-key`). `bin/console nexus:keys:init` writes them, `nexus:keys:rotate <purpose>` adds a new active key.
 *
 * Without the directory (development, tests, installations from before HP-07) every purpose gets the key that was derived from `APP_SECRET` until now
 * (HKDF-SHA256 with the same `info` as before, kid `d0`), so nothing stored becomes unreadable. That legacy key also stays readable once a keyring exists:
 * `nexus:secrets:rewrap` moves the stored secrets to the active key, after which `APP_SECRET` decrypts nothing any more.
 */
final class Keys
{
    public const SECRETS = 'secrets';
    public const REAUTH = 'reauth';
    public const SIGNED_LINKS = 'signed-links';
    public const SSO = 'sso';
    public const CSRF = 'csrf';
    public const PURPOSES = [self::SECRETS, self::REAUTH, self::SIGNED_LINKS, self::SSO, self::CSRF];

    public const LEGACY_KID = 'd0';
    private const LEGACY_INFO = [
        self::SECRETS => 'opennexus.secrets',
        self::REAUTH => 'opennexus.reauth',
        self::SIGNED_LINKS => 'opennexus.signed-links',
        self::SSO => 'integration.sso',
        self::CSRF => 'opennexus.csrf',
    ];

    /** @var array<string, array<string, string>> purpose => kid => key, active first */
    private array $loaded = [];

    public function __construct(
        #[Autowire('%env(APP_SECRET)%')] private readonly string $appSecret,
        #[Autowire('%env(default::NEXUS_KEYRING_DIR)%')] private readonly ?string $dir = null,
    ) {
    }

    public function key(string $purpose): string
    {
        return $this->keys($purpose)[$this->activeKid($purpose)];
    }

    public function activeKid(string $purpose): string
    {
        return array_key_first($this->keys($purpose));
    }

    /** @return array<string, string> every key of the purpose that may still be read, active first; the legacy key last */
    public function keys(string $purpose): array
    {
        if (!isset($this->loaded[$purpose])) {
            isset(self::LEGACY_INFO[$purpose]) || throw new \InvalidArgumentException('unknown key purpose '.$purpose);
            $legacy = hash_hkdf('sha256', $this->appSecret, 32, self::LEGACY_INFO[$purpose]);
            $this->loaded[$purpose] = ($this->fromFile($purpose) ?? []) + [self::LEGACY_KID => $legacy];
        }

        return $this->loaded[$purpose];
    }

    public function hasKeyring(): bool
    {
        return $this->dir !== null && $this->dir !== '';
    }

    public function file(string $purpose): string
    {
        $this->hasKeyring() || throw new \RuntimeException('NEXUS_KEYRING_DIR is not set');

        return rtrim((string) $this->dir, '/').'/'.$purpose.'.keys';
    }

    /** @return array<string, string>|null */
    private function fromFile(string $purpose): ?array
    {
        if (!$this->hasKeyring()) {
            return null;
        }
        $file = $this->file($purpose);
        clearstatcache(true, $file);
        $stat = @stat($file) ?: throw new \RuntimeException('key file missing: '.$file.' (bin/console nexus:keys:init)');
        ($stat['mode'] & 0o077) === 0 || throw new \RuntimeException('key file is readable by others, refused: '.$file.' (chmod 400)');

        return self::parse((string) file_get_contents($file), $file);
    }

    /** @return array<string, string> */
    public static function parse(string $content, string $where = 'key file'): array
    {
        $keys = [];
        foreach (preg_split('/\r?\n/', trim($content)) ?: [] as $line) {
            if (!preg_match('/^([a-z0-9]{1,16}) ([A-Za-z0-9+\/]{43}=)$/', trim($line), $m) || $m[1] === self::LEGACY_KID || isset($keys[$m[1]])) {
                throw new \RuntimeException('damaged '.$where.': every line is "<kid> <base64 of 32 bytes>", kids unique and not "'.self::LEGACY_KID.'"');
            }
            $keys[$m[1]] = (string) base64_decode($m[2], true);
        }
        $keys !== [] || throw new \RuntimeException('empty '.$where);

        return $keys;
    }

    public static function line(?string $kid = null): string
    {
        return ($kid ?? 'k'.gmdate('ymdHis')).' '.base64_encode(random_bytes(32));
    }
}
