<?php

declare(strict_types=1);

namespace App\Console;

use App\Security\Keys;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * HP-07: the keyring in `NEXUS_KEYRING_DIR`, one file per purpose (mode 0600, owner = the user running this, i.e. the panel's PHP user).
 *
 *   nexus:keys init               writes the files that are missing (existing ones are never touched)
 *   nexus:keys rotate <purpose>   puts a new active key first; older keys stay readable (secrets: then nexus:secrets:rewrap)
 *   nexus:keys status             kid and number of keys per purpose, nothing secret
 */
#[AsCommand('nexus:keys', 'Keyring per purpose (HP-07): init | rotate <purpose> | status')]
final readonly class KeysCommand
{
    public function __construct(private Keys $keys)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('init, rotate or status')] string $action, #[Argument('purpose for rotate')] ?string $purpose = null): int
    {
        if (!$this->keys->hasKeyring()) {
            $io->error('NEXUS_KEYRING_DIR is not set: every purpose uses the key derived from APP_SECRET (legacy).');

            return $action === 'status' ? 0 : 1;
        }
        switch ($action) {
            case 'init':
                foreach (Keys::PURPOSES as $p) {
                    $file = $this->keys->file($p);
                    if (is_file($file)) {
                        $io->writeln($p.': exists');
                        continue;
                    }
                    self::write($file, Keys::line()."\n");
                    $io->writeln($p.': written');
                }
                break;
            case 'rotate':
                in_array($purpose, Keys::PURPOSES, true) || throw new \InvalidArgumentException('purpose must be one of '.implode(', ', Keys::PURPOSES));
                $file = $this->keys->file($purpose);
                $old = Keys::parse((string) @file_get_contents($file), $file); // a damaged file is never rewritten
                $kid = 'k'.gmdate('ymdHis');
                isset($old[$kid]) && throw new \RuntimeException('a key was added this second already');
                $lines = [Keys::line($kid)];
                foreach ($old as $k => $raw) {
                    $lines[] = $k.' '.base64_encode($raw);
                }
                self::write($file, implode("\n", $lines)."\n");
                $io->writeln($purpose.': new active key '.$kid.($purpose === Keys::SECRETS ? ' (next: bin/console nexus:secrets:rewrap)' : ''));
                break;
            case 'status':
                foreach (Keys::PURPOSES as $p) {
                    $io->writeln($p.': active '.$this->keys->activeKid($p).', '.(count($this->keys->keys($p)) - 1).' key(s) in the file');
                }
                break;
            default:
                throw new \InvalidArgumentException('action must be init, rotate or status');
        }

        return 0;
    }

    /** Atomic and private from the first byte: temp file with mode 0600 in the same directory, then rename. */
    private static function write(string $file, string $content): void
    {
        $dir = dirname($file);
        is_dir($dir) || mkdir($dir, 0o700, true) || throw new \RuntimeException('cannot create '.$dir);
        $old = umask(0o077);
        try {
            $tmp = tempnam($dir, '.keys') ?: throw new \RuntimeException('cannot write in '.$dir);
            chmod($tmp, 0o600);
            file_put_contents($tmp, $content) === strlen($content) || throw new \RuntimeException('cannot write '.$tmp);
            rename($tmp, $file) || throw new \RuntimeException('cannot replace '.$file);
        } finally {
            umask($old);
        }
    }
}
