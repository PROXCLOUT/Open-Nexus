<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\TestCase;

/** The strict table of the fake (NexusdOps) says the same as the contract: same operations, same top-level fields, same optional ones. */
final class NexusdOpsTableTest extends TestCase
{
    /** @return array<string, array{list<string>, list<string>}> op => [required, optional] top-level fields of contracts/nexusd-ops.md */
    private function documented(): array
    {
        $ops = [];
        preg_match_all('/^\| (`[a-z_]+\.[a-z_.]+`(?: \/ `[a-z_]+\.[a-z_.]+`)*) \| (.*?) \| .* \|$/m', file_get_contents(dirname(__DIR__, 4).'/contracts/nexusd-ops.md'), $rows, PREG_SET_ORDER);
        foreach ($rows as [, $names, $args]) {
            preg_match_all('/`([a-z_.]+)`/', $names, $n);
            $fields = [[], []];
            if (preg_match('/^`\{(.*)\}`/', trim($args), $m)) {
                $depth = 0;
                $parts = [''];
                foreach (str_split($m[1]) as $c) {
                    $depth += in_array($c, ['{', '[', '('], true) ? 1 : (in_array($c, ['}', ']', ')'], true) ? -1 : 0);
                    $c === ',' && $depth === 0 ? $parts[] = '' : $parts[count($parts) - 1] .= $c;
                }
                foreach (array_filter(array_map('trim', $parts)) as $part) {
                    preg_match('/^([A-Za-z0-9]+)(\?)?/', $part, $f);
                    $fields[isset($f[2]) ? 1 : 0][] = $f[1];
                }
            }
            foreach ($n[1] as $op) {
                $ops[$op] = $fields;
            }
        }

        return $ops;
    }

    public function testTheTableMatchesTheContract(): void
    {
        $table = NexusdOps::table();
        $documented = $this->documented();
        // fields the contract adds in prose, not in the table row ("Laufzeiten und Pakete": `workload.deploy` gets `node`, `php` and, for runtime binary, `binary`; "Eigene Compose-Stacks": `stack`)
        foreach (['workload.deploy' => ['node', 'php', 'binary', 'stack']] as $op => $fields) {
            $documented[$op][1] = [...$documented[$op][1], ...$fields];
        }
        // the image fields are written as "nur bei `runtime: image`: ports, volumes, limits, egress, upstream" (read as required fields by this parser) and `tag\|digest` as one field
        $documented['workload.deploy'][0] = array_values(array_diff($documented['workload.deploy'][0], ['nur', 'volumes', 'limits', 'egress', 'upstream']));
        $documented['workload.deploy'][1] = [...$documented['workload.deploy'][1], 'ports', 'volumes', 'limits', 'egress', 'upstream'];
        $documented['image.resolve'] = [['name'], ['tag', 'digest']];
        self::assertSame([], array_diff(array_keys($documented), array_keys($table)), 'operations of the contract missing in the fake');
        foreach ($table as $op => $schema) {
            self::assertArrayHasKey($op, $documented, "{$op} is not in the contract");
            $required = array_values(array_filter(array_map(static fn ($k) => str_ends_with((string) $k, '?') ? null : $k, array_keys($schema)), static fn ($k) => $k !== null && $k !== '|null'));
            $optional = array_values(array_map(static fn ($k) => rtrim((string) $k, '?'), array_filter(array_keys($schema), static fn ($k) => str_ends_with((string) $k, '?'))));
            self::assertEqualsCanonicalizing($documented[$op][0], $required, "required fields of {$op}");
            self::assertEqualsCanonicalizing($documented[$op][1], $optional, "optional fields of {$op}");
        }
    }

    public function testUnknownAndMissingFieldsAreRejected(): void
    {
        $cell = 'c-'.str_repeat('0', 26);
        self::assertNull(NexusdOps::violation('cell.start', ['name' => $cell]));
        self::assertStringContainsString('unknown field', (string) NexusdOps::violation('cell.start', ['name' => $cell, 'extra' => 1]));
        self::assertStringContainsString('missing field', (string) NexusdOps::violation('cell.start', []));
        self::assertStringContainsString('invalid value', (string) NexusdOps::violation('cell.start', ['name' => 'subscription-slug']));
        self::assertStringContainsString('unknown op', (string) NexusdOps::violation('cell.nuke', []));
    }
}
