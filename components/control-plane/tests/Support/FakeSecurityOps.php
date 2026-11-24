<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Nexusd\NexusdException;

/**
 * `waf.config.set` and `ips.*` of the fake nexusd: remembers the last configuration, finds the forbidden things the real one rejects (directives, ids),
 * keeps bans. Knobs: `$wafErrors` (errors reported for the next check), `$protected` (addresses `ips.ban` refuses).
 */
final class FakeSecurityOps
{
    /** @var array<string, mixed>|null last applied configuration (not validateOnly) */
    public ?array $waf = null;
    /** @var list<array<string, mixed>> every validateOnly/dry-run call */
    public array $checks = [];
    /** @var list<array<string, mixed>> errors to report for the next validateOnly call */
    public array $wafErrors = [];
    /** @var array<string, mixed>|null */
    public ?array $ips = null;
    /** @var array<string, array<string, mixed>> decisionId => ban */
    public array $bans = [];
    /** @var list<string> */
    public array $protected = [];
    private int $n = 0;

    /** @param array<string, mixed> $args @return array<string, mixed> */
    public function handle(string $op, array $args): array
    {
        return match ($op) {
            'waf.config.set' => $this->waf($args),
            'ips.config.set' => $this->config($args),
            'ips.decisions.list' => ['decisions' => array_values($this->bans), 'cursor' => null],
            'ips.ban' => $this->ban($args),
            'ips.unban' => $this->unban($args),
            default => [],
        };
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function waf(array $args): array
    {
        $result = ['applied' => false, 'hash' => 'h'.substr(sha1(json_encode($args)), 0, 16), 'errors' => [], 'warnings' => [], 'results' => null, 'coreVersion' => '3.3.3', 'reloadedAt' => gmdate('Y-m-d\TH:i:s\Z')];
        if ($args['dryRun'] !== null) {
            $this->checks[] = $args;

            return ['results' => array_map(static fn (array $s, int $i) => ['index' => $i, 'label' => $s['label'] ?? null, 'action' => str_contains($s['path'], 'attack') ? 'block' : 'allow', 'status' => str_contains($s['path'], 'attack') ? 403 : 200, 'matchedRules' => []], $args['dryRun']['samples'], array_keys($args['dryRun']['samples']))] + $result;
        }
        if ($args['validateOnly']) {
            $this->checks[] = $args;
            $result['errors'] = $this->wafErrors;
            $this->wafErrors = [];

            return $result;
        }
        $this->waf = $args;

        return ['applied' => true] + $result;
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function config(array $args): array
    {
        $this->ips = $args;

        return ['engine' => $args['engine'], 'version' => $args['engine'] === 'crowdsec' ? '1.6.4' : '1.1.0', 'applied' => true, 'scenarios' => array_map(static fn (array $s) => ['id' => $s['id'], 'enabled' => $s['enabled']], $args['scenarios']), 'consoleEnrolled' => ($args['console']['enrollmentKey'] ?? '') !== ''];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function ban(array $args): array
    {
        foreach ($this->protected as $p) {
            $p === $args['target'] && throw new NexusdException('ips.target_protected', 400);
        }
        $id = 'nd'.++$this->n;
        $this->bans[$id] = ['id' => $id, 'target' => $args['target'], 'origin' => 'manual', 'reason' => $args['reason']];

        return ['decisionId' => $id, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + $args['durationSeconds'])];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function unban(array $args): array
    {
        unset($this->bans[$args['decisionId']]);

        return [];
    }
}
