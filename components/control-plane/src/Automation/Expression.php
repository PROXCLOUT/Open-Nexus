<?php

declare(strict_types=1);

namespace App\Automation;

/**
 * Conditions of the step `condition`: comparisons (`==`, `!=`, `<`, `>`, `<=`, `>=`, `in`), `and`, `or`, `not`, parentheses, literals
 * (text in quotes, numbers, true, false, null, lists `['a', 'b']`) and paths into `trigger.…` and `steps.<id>.…`.
 * It is parsed by a small recursive-descent parser and evaluated on data: no functions, no loops, nothing is ever executed.
 */
final class Expression
{
    public const MAX_LENGTH = 500;
    private const MAX_DEPTH = 12;

    /** @var list<array{string, mixed}> */
    private array $tokens = [];
    private int $pos = 0;
    private int $depth = 0;

    private function __construct()
    {
    }

    /**
     * Checks the syntax.
     *
     * @throws \InvalidArgumentException
     */
    public static function validate(string $expression): void
    {
        self::parse($expression);
    }

    /**
     * @param array<string, mixed> $context roots `trigger` and `steps`
     *
     * @throws \InvalidArgumentException syntax error
     */
    public static function evaluate(string $expression, array $context): bool
    {
        return self::truthy(self::run(self::parse($expression), $context));
    }

    /** @return array<mixed> syntax tree */
    private static function parse(string $expression): array
    {
        strlen($expression) <= self::MAX_LENGTH || throw new \InvalidArgumentException('too_long');
        $p = new self();
        $p->tokens = self::tokenize($expression);
        $tree = $p->or();
        $p->pos === count($p->tokens) || throw new \InvalidArgumentException('unexpected_token');

        return $tree;
    }

    /** @return list<array{string, mixed}> */
    private static function tokenize(string $s): array
    {
        $tokens = [];
        $i = 0;
        $n = strlen($s);
        while ($i < $n) {
            $c = $s[$i];
            if (ctype_space($c)) {
                ++$i;
            } elseif (in_array($c, ['(', ')', '[', ']', ','], true)) {
                $tokens[] = ['punct', $c];
                ++$i;
            } elseif (preg_match('/\G(==|!=|<=|>=|<|>)/A', $s, $m, 0, $i) === 1) {
                $tokens[] = ['op', $m[1]];
                $i += strlen($m[1]);
            } elseif ($c === "'" || $c === '"') {
                $end = strpos($s, $c, $i + 1);
                $end === false && throw new \InvalidArgumentException('unterminated_string');
                $tokens[] = ['lit', substr($s, $i + 1, $end - $i - 1)];
                $i = $end + 1;
            } elseif (preg_match('/\G-?\d+(?:\.\d+)?/A', $s, $m, 0, $i) === 1) {
                $tokens[] = ['lit', str_contains($m[0], '.') ? (float) $m[0] : (int) $m[0]];
                $i += strlen($m[0]);
            } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_-]*(?:\.[A-Za-z0-9_-]+)*/A', $s, $m, 0, $i) === 1) {
                $word = $m[0];
                $tokens[] = match ($word) {
                    'and', 'or', 'not', 'in' => ['kw', $word],
                    'true' => ['lit', true],
                    'false' => ['lit', false],
                    'null' => ['lit', null],
                    default => ['path', $word],
                };
                $i += strlen($word);
            } else {
                throw new \InvalidArgumentException('unexpected_character');
            }
        }

        return $tokens;
    }

    /** @return array<mixed> */
    private function or(): array
    {
        $left = $this->and();
        while ($this->is('kw', 'or')) {
            ++$this->pos;
            $left = ['or', $left, $this->and()];
        }

        return $left;
    }

    /** @return array<mixed> */
    private function and(): array
    {
        $left = $this->not();
        while ($this->is('kw', 'and')) {
            ++$this->pos;
            $left = ['and', $left, $this->not()];
        }

        return $left;
    }

    /** @return array<mixed> */
    private function not(): array
    {
        if ($this->is('kw', 'not')) {
            ++$this->pos;
            ++$this->depth > self::MAX_DEPTH && throw new \InvalidArgumentException('too_deep');
            $node = ['not', $this->not()];
            --$this->depth;

            return $node;
        }

        return $this->comparison();
    }

    /** @return array<mixed> */
    private function comparison(): array
    {
        $left = $this->primary();
        $t = $this->tokens[$this->pos] ?? null;
        if ($t !== null && ($t[0] === 'op' || $t === ['kw', 'in'])) {
            ++$this->pos;

            return ['cmp', $t[1], $left, $this->primary()];
        }

        return $left;
    }

    /** @return array<mixed> */
    private function primary(): array
    {
        $t = $this->tokens[$this->pos] ?? throw new \InvalidArgumentException('unexpected_end');
        ++$this->pos;
        if ($t[0] === 'lit') {
            return ['lit', $t[1]];
        }
        if ($t[0] === 'path') {
            $root = explode('.', $t[1])[0];
            in_array($root, ['trigger', 'steps'], true) || throw new \InvalidArgumentException('unknown_root');

            return ['path', $t[1]];
        }
        if ($t === ['punct', '(']) {
            ++$this->depth > self::MAX_DEPTH && throw new \InvalidArgumentException('too_deep');
            $inner = $this->or();
            $this->is('punct', ')') || throw new \InvalidArgumentException('missing_paren');
            ++$this->pos;
            --$this->depth;

            return $inner;
        }
        if ($t === ['punct', '[']) {
            $items = [];
            while (!$this->is('punct', ']')) {
                $items[] = $this->primary();
                if ($this->is('punct', ',')) {
                    ++$this->pos;
                } elseif (!$this->is('punct', ']')) {
                    throw new \InvalidArgumentException('bad_list');
                }
                count($items) > 50 && throw new \InvalidArgumentException('list_too_long');
            }
            ++$this->pos;

            return ['list', $items];
        }

        throw new \InvalidArgumentException('unexpected_token');
    }

    private function is(string $type, string $value): bool
    {
        return ($this->tokens[$this->pos] ?? null) === [$type, $value];
    }

    /**
     * @param array<mixed>         $node
     * @param array<string, mixed> $context
     */
    private static function run(array $node, array $context): mixed
    {
        switch ($node[0]) {
            case 'lit':
                return $node[1];
            case 'path':
                return Template::lookup($node[1], $context);
            case 'list':
                return array_map(static fn (array $n) => self::run($n, $context), $node[1]);
            case 'not':
                return !self::truthy(self::run($node[1], $context));
            case 'and':
                return self::truthy(self::run($node[1], $context)) && self::truthy(self::run($node[2], $context));
            case 'or':
                return self::truthy(self::run($node[1], $context)) || self::truthy(self::run($node[2], $context));
            default:
                return self::compare($node[1], self::run($node[2], $context), self::run($node[3], $context));
        }
    }

    private static function compare(string $op, mixed $a, mixed $b): bool
    {
        if ($op === 'in') {
            return match (true) {
                is_array($b) => in_array($a, $b, false),
                is_string($b) && is_scalar($a) => $a !== '' && str_contains($b, (string) $a),
                default => false,
            };
        }
        if (is_numeric($a) && is_numeric($b) && !is_bool($a) && !is_bool($b)) {
            [$a, $b] = [$a + 0, $b + 0];
        }
        if (is_array($a) || is_array($b)) {
            return match ($op) {
                '==' => $a === $b,
                '!=' => $a !== $b,
                default => false,
            };
        }

        return match ($op) {
            '==' => $a == $b,
            '!=' => $a != $b,
            '<' => $a !== null && $b !== null && $a < $b,
            '>' => $a !== null && $b !== null && $a > $b,
            '<=' => $a !== null && $b !== null && $a <= $b,
            default => $a !== null && $b !== null && $a >= $b,
        };
    }

    private static function truthy(mixed $v): bool
    {
        return is_array($v) ? $v !== [] : (bool) $v && $v !== 'false' && $v !== '0';
    }
}
