<?php

declare(strict_types=1);

namespace App\Store;

/**
 * Static checks of Store scripts (ADR-0018): hard rules (size, encoding, egress entries) are errors and block saving or publishing,
 * risky patterns are warnings. PHP never starts a process, so there is no `shellcheck` here (`shellcheck: false` in the result).
 */
final class ScriptChecker
{
    public const PHASES = ['install', 'update', 'uninstall', 'healthcheck'];
    public const MAX_BYTES = 65536;

    /**
     * @param array<string, string|null> $scripts phase => text
     * @param list<string>               $egress  declared `host:port` entries
     *
     * @return list<array{phase: string|null, severity: string, rule: string, line: int|null, params: array<string, scalar>}>
     */
    public function check(array $scripts, array $egress): array
    {
        $findings = [];
        foreach ($egress as $entry) {
            $reason = self::egressProblem($entry);
            $reason === null || $findings[] = self::finding(null, 'error', $reason, null, ['entry' => $entry]);
        }
        $hosts = array_map(static fn (string $e) => strtolower(substr($e, 0, (int) strrpos($e, ':'))), $egress);
        $any = false;
        foreach (self::PHASES as $phase) {
            $text = $scripts[$phase] ?? null;
            if ($text === null || $text === '') {
                continue;
            }
            $any = true;
            if (strlen($text) > self::MAX_BYTES) {
                $findings[] = self::finding($phase, 'error', 'store.finding.too_large', null, ['maxKB' => self::MAX_BYTES / 1024]);

                continue;
            }
            if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
                $findings[] = self::finding($phase, 'error', 'store.finding.not_utf8', null);

                continue;
            }
            foreach (explode("\n", $text) as $i => $line) {
                $code = trim(preg_replace('/(^|\s)#.*$/', '', $line) ?? $line);
                if ($code === '') {
                    continue;
                }
                $this->line($findings, $phase, $i + 1, $code, $hosts);
            }
        }
        $any || $findings[] = self::finding(null, 'warning', 'store.finding.no_scripts', null);

        return $findings;
    }

    /** @param list<array<string, mixed>> $findings @param list<string> $hosts */
    private function line(array &$findings, string $phase, int $n, string $code, array $hosts): void
    {
        if (preg_match('/\b(curl|wget)\b[^|;&]*\|\s*(sudo\s+)?(ba|da|z)?sh\b/', $code) === 1) {
            preg_match_all('~https?://([A-Za-z0-9.-]+)~', $code, $m);
            $undeclared = array_values(array_filter($m[1], static fn (string $h) => !in_array(strtolower($h), $hosts, true)));
            if ($m[1] === [] || $undeclared !== []) {
                $findings[] = self::finding($phase, 'warning', 'store.finding.pipe_to_shell', $n, ['host' => $undeclared[0] ?? '']);
            }
        }
        if (preg_match('~\brm\s+(-[a-zA-Z]*[rR][a-zA-Z]*[fF]?|-[a-zA-Z]*[fF][a-zA-Z]*[rR])\s+(--no-preserve-root\s+)?/(\*|\s|$)~', $code) === 1) {
            $findings[] = self::finding($phase, 'warning', 'store.finding.rm_root', $n);
        }
        if (preg_match('/\[\[|<<<|^function\s|^source\s|\becho\s+-e\b/', $code) === 1) {
            $findings[] = self::finding($phase, 'warning', 'store.finding.bashism', $n);
        }
    }

    /** null = valid; otherwise the finding rule. Port 25 never, no private or local targets. */
    public static function egressProblem(string $entry): ?string
    {
        if (preg_match('/^((\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?):([0-9]{1,5}(-[0-9]{1,5})?)$/', $entry, $m) !== 1) {
            return 'store.finding.egress_invalid';
        }
        [$from, $to] = array_map('intval', explode('-', $m[4])) + [1 => (int) $m[4]];
        if ($from < 1 || $to > 65535 || $from > $to) {
            return 'store.finding.egress_invalid';
        }
        if ($from <= 25 && 25 <= $to) {
            return 'store.finding.egress_port25';
        }
        $host = strtolower($m[1]);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false ? 'store.finding.egress_private' : null;
        }
        if ($host === 'localhost' || preg_match('/\.(local|localhost|internal|lan|home|corp)$/', $host) === 1 || !str_contains($host, '.')) {
            return 'store.finding.egress_private';
        }

        return null;
    }

    /** @param array<string, scalar> $params @return array{phase: string|null, severity: string, rule: string, line: int|null, params: array<string, scalar>} */
    private static function finding(?string $phase, string $severity, string $rule, ?int $line, array $params = []): array
    {
        return ['phase' => $phase, 'severity' => $severity, 'rule' => $rule, 'line' => $line, 'params' => $params];
    }

    /** @param list<array{severity: string}> $findings */
    public static function hasErrors(array $findings): bool
    {
        return array_filter($findings, static fn (array $f) => $f['severity'] === 'error') !== [];
    }
}
