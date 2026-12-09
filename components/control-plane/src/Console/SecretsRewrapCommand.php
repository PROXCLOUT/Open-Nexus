<?php

declare(strict_types=1);

namespace App\Console;

use App\Security\Secrets;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * HP-07: moves every stored secret to the active `secrets` key (format v2 with key id and AAD). It does not need to know where secrets live: it reads every
 * text value of every table (and every string inside JSON values) and re-encrypts exactly those that decrypt with a key of the keyring or the legacy
 * APP_SECRET key. AES-GCM authenticates, so a value that is not a ciphertext of ours never decrypts and is never touched. Idempotent; `--dry-run` only counts.
 * Each table is written in one transaction; a value that cannot be decrypted stays as it is (nothing is lost).
 */
#[AsCommand('nexus:secrets:rewrap', 'Re-encrypt stored secrets with the active key of the keyring (HP-07); idempotent, --dry-run only counts')]
final readonly class SecretsRewrapCommand
{
    private const CANDIDATE = '~^(v2\.[a-z0-9]{1,16}\.)?[A-Za-z0-9+/]{38,}={0,2}$~';

    public function __construct(private Connection $db, private Secrets $secrets)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Only count, change nothing')] bool $dryRun = false): int
    {
        $total = 0;
        $sm = $this->db->createSchemaManager();
        foreach ($sm->listTables() as $table) {
            $pk = array_map(static fn ($n) => $n->getIdentifier()->getValue(), $table->getPrimaryKeyConstraint()?->getColumnNames() ?? []);
            if ($pk === []) {
                continue;
            }
            $name = $table->getObjectName()->getUnqualifiedName()->getValue();
            $updates = [];
            foreach ($table->getColumns() as $column) {
                $col = $column->getObjectName()->getIdentifier()->getValue();
                if (in_array($col, $pk, true)) {
                    continue;
                }
                $q = $this->db->quoteSingleIdentifier(...);
                $sql = 'SELECT '.implode(', ', array_map($q, $pk)).', '.$q($col).' AS v FROM '.$q($name).' WHERE '.$q($col).' IS NOT NULL';
                foreach ($this->db->iterateAssociative($sql) as $row) {
                    $value = $row['v'];
                    unset($row['v']);
                    if (!is_string($value) || strlen($value) < 40) {
                        continue;
                    }
                    $new = $this->rewrapValue($value);
                    if ($new !== null) {
                        $updates[] = [$col, $new, $row];
                    }
                }
            }
            if ($updates !== [] && !$dryRun) {
                $this->db->transactional(function () use ($name, $updates): void {
                    foreach ($updates as [$col, $new, $where]) {
                        $this->db->update($this->db->quoteSingleIdentifier($name), [$this->db->quoteSingleIdentifier($col) => $new], array_combine(array_map($this->db->quoteSingleIdentifier(...), array_keys($where)), $where));
                    }
                });
            }
            $updates === [] || $io->writeln($name.'='.count($updates));
            $total += count($updates);
        }
        $io->success($dryRun ? "{$total} value(s) would be re-encrypted." : "{$total} value(s) re-encrypted.");

        return 0;
    }

    /** The value with every secret under the active key, null if nothing in it changes */
    private function rewrapValue(string $value): ?string
    {
        if (preg_match(self::CANDIDATE, $value) === 1) {
            return $this->secrets->needsRewrap($value) ? $this->secrets->encrypt($this->secrets->decrypt($value)) : null;
        }
        if (!in_array($value[0], ['{', '['], true)) {
            return null;
        }
        $data = json_decode($value, false);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        $changed = false;
        $data = $this->walk($data, $changed);

        return $changed ? json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) : null;
    }

    private function walk(mixed $node, bool &$changed): mixed
    {
        if (is_string($node)) {
            if (strlen($node) >= 40 && preg_match(self::CANDIDATE, $node) === 1 && $this->secrets->needsRewrap($node)) {
                $changed = true;

                return $this->secrets->encrypt($this->secrets->decrypt($node));
            }

            return $node;
        }
        if (is_array($node)) {
            return array_map(fn (mixed $v) => $this->walk($v, $changed), $node);
        }
        if ($node instanceof \stdClass) {
            foreach (get_object_vars($node) as $k => $v) {
                $node->{$k} = $this->walk($v, $changed);
            }
        }

        return $node;
    }
}
