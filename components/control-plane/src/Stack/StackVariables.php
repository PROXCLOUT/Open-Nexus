<?php

declare(strict_types=1);

namespace App\Stack;

use App\Api\ProblemException;
use App\Entity\Stack;
use App\Entity\StackVariable;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The variable store of a stack (ADR-0030 section 5): per Compose service, values always encrypted (`Secrets`), a secret one never shown again.
 * Files of the repository are never a source (`env_file` only names a set). The values reach nexusd only in `workload.deploy` and
 * `workload.restart` (`env`, nested per service) and never an event, log, answer or audit entry.
 */
final readonly class StackVariables
{
    public const NAME = '/^[A-Z_][A-Z0-9_]{0,63}$/';
    public const SERVICE = '/^[a-z][a-z0-9-]{0,30}$/';
    public const MAX_VALUE = 4096;
    public const MAX_PER_SERVICE = 128;
    /** A name like this is a secret unless the operator says otherwise */
    private const SECRET_NAME = '/(PASSWORD|PASSWD|SECRET|TOKEN|KEY|CREDENTIAL|PRIVATE|SALT|DSN|CERT)/i';

    public function __construct(private EntityManagerInterface $em, private Secrets $secrets)
    {
    }

    /** @return list<array{service: string, name: string, secret: bool, value: string|null, updatedAt: string}> a secret has no value here, ever */
    public function list(Stack $stack): array
    {
        $out = [];
        foreach ($this->all($stack) as $v) {
            $out[] = ['service' => $v->getService(), 'name' => $v->getName(), 'secret' => $v->isSecret(), 'value' => $v->isSecret() ? null : $this->open($stack, $v), 'updatedAt' => $v->getUpdatedAt()->format('Y-m-d\TH:i:s\Z')];
        }
        usort($out, static fn (array $a, array $b): int => [$a['service'], $a['name']] <=> [$b['service'], $b['name']]);

        return $out;
    }

    /**
     * Sets one variable. An existing secret needs a new value to stop being a secret (it would otherwise be readable). Returns whether anything changed.
     *
     * @throws ProblemException 422 stack.variable_invalid
     */
    public function set(Stack $stack, string $service, string $name, ?string $value, ?bool $secret = null): bool
    {
        $service = self::service($service);
        preg_match(self::NAME, $name) === 1 || throw new ProblemException(422, 'stack.variable_invalid', ['field' => 'name']);
        $existing = $this->find($stack, $service, $name);
        if ($value === null) {
            $existing !== null && $secret === true || throw new ProblemException(422, 'stack.variable_invalid', ['field' => 'value']);
            if ($existing->isSecret()) {
                return false;
            }
            $existing->set($existing->getValue(), true);
            $this->em->flush();

            return true;
        }
        (strlen($value) <= self::MAX_VALUE && preg_match('/[\x00\r\n]/', $value) !== 1) || throw new ProblemException(422, 'stack.variable_invalid', ['field' => 'value']);
        $secret ??= $existing?->isSecret() ?? preg_match(self::SECRET_NAME, $name) === 1;
        if ($existing === null && $this->count($stack, $service) >= self::MAX_PER_SERVICE) {
            throw new ProblemException(422, 'stack.variable_invalid', ['field' => 'name', 'reason' => 'too_many']);
        }
        $sealed = $this->secrets->encrypt($value); // no encryption context: `nexus:secrets:rewrap` re-encrypts every column generically
        if ($existing === null) {
            $this->em->persist(new StackVariable($stack, $service, $name, $sealed, $secret));
        } else {
            $existing->set($sealed, $secret);
        }
        $stack->bumpVariables();
        $this->em->flush();

        return true;
    }

    public function delete(Stack $stack, string $service, string $name): bool
    {
        $existing = $this->find($stack, self::service($service), $name);
        if ($existing === null) {
            return false;
        }
        $this->em->remove($existing);
        $stack->bumpVariables();
        $this->em->flush();

        return true;
    }

    /**
     * Reads a pasted `.env` block (KEY=VALUE per line, `export`, quotes, `#` comments). Names that are no valid variable names, lines without
     * `=`, values with a line break and doublets are skipped and reported by line number; values are never reported.
     *
     * @return array{items: list<array{name: string, value: string}>, skipped: list<array{line: int, reason: string}>}
     */
    public static function parseDotenv(string $text): array
    {
        $items = [];
        $skipped = [];
        $seen = [];
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $raw) {
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$/', $line, $m) !== 1) {
                $skipped[] = ['line' => $i + 1, 'reason' => 'syntax'];
                continue;
            }
            [, $name, $rest] = $m;
            if (preg_match(self::NAME, $name) !== 1) {
                $skipped[] = ['line' => $i + 1, 'reason' => 'name'];
                continue;
            }
            $value = self::dotenvValue(ltrim($rest));
            if ($value === null || strlen($value) > self::MAX_VALUE) {
                $skipped[] = ['line' => $i + 1, 'reason' => 'value'];
                continue;
            }
            if (isset($seen[$name])) {
                $skipped[] = ['line' => $i + 1, 'reason' => 'duplicate'];
                continue;
            }
            $seen[$name] = true;
            $items[] = ['name' => $name, 'value' => $value];
        }

        return ['items' => $items, 'skipped' => $skipped];
    }

    private static function dotenvValue(string $rest): ?string
    {
        if ($rest !== '' && ($rest[0] === '"' || $rest[0] === "'")) {
            $quote = $rest[0];
            $end = false;
            $out = '';
            for ($i = 1, $n = strlen($rest); $i < $n; ++$i) {
                $c = $rest[$i];
                if ($c === $quote) {
                    $end = true;
                    break;
                }
                if ($quote === '"' && $c === '\\' && $i + 1 < $n) {
                    $next = $rest[++$i];
                    $out .= ['n' => "\n", 't' => "\t", '"' => '"', '\\' => '\\', '$' => '$'][$next] ?? '\\'.$next;
                    continue;
                }
                $out .= $c;
            }

            return $end && preg_match('/[\x00\r\n]/', $out) !== 1 ? $out : null;
        }
        $value = trim((string) preg_replace('/\s+#.*$/', '', $rest));

        return preg_match('/[\x00]/', $value) === 1 ? null : $value;
    }

    /** Is this name one a person would keep secret? (default for an import) */
    public static function looksSecret(string $name): bool
    {
        return preg_match(self::SECRET_NAME, $name) === 1;
    }

    /**
     * What `workload.deploy` and `workload.restart` take: `{service: {NAME: value}}`, every service of the file present (a service without
     * variables gets an empty object, so the nested form is complete).
     *
     * @param list<string> $services the services of the Compose file
     *
     * @return array<string, array<string, string>>
     */
    public function forDeploy(Stack $stack, array $services): array
    {
        $env = array_fill_keys($services, []);
        foreach ($this->all($stack) as $v) {
            isset($env[$v->getService()]) && $env[$v->getService()][$v->getName()] = $this->open($stack, $v);
        }

        return $env;
    }

    /** @return list<string> `service.NAME` of every `${NAME}` without a default that the store does not hold (an empty value counts as set) */
    public function missing(Stack $stack, ?array $compose): array
    {
        $have = [];
        foreach ($this->all($stack) as $v) {
            $have[$v->getService().'.'.$v->getName()] = true;
        }

        return array_values(array_map(
            static fn (array $r): string => $r['service'].'.'.$r['name'],
            array_filter(StackModel::required($compose), static fn (array $r): bool => !isset($have[$r['service'].'.'.$r['name']])),
        ));
    }

    /** @throws ProblemException 422 */
    public static function service(string $service): string
    {
        preg_match(self::SERVICE, $service) === 1 || throw new ProblemException(422, 'stack.variable_invalid', ['field' => 'service']);

        return $service;
    }

    /** @return list<StackVariable> */
    private function all(Stack $stack): array
    {
        return $this->em->getRepository(StackVariable::class)->findBy(['stack' => $stack]);
    }

    private function find(Stack $stack, string $service, string $name): ?StackVariable
    {
        return $this->em->getRepository(StackVariable::class)->findOneBy(['stack' => $stack, 'service' => $service, 'name' => $name]);
    }

    private function count(Stack $stack, string $service): int
    {
        return $this->em->getRepository(StackVariable::class)->count(['stack' => $stack, 'service' => $service]);
    }

    private function open(Stack $stack, StackVariable $v): string
    {
        return $this->secrets->decrypt($v->getValue());
    }
}
