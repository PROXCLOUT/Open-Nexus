<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

/**
 * First line of defence for own rules, before anything goes to the edge: forbidden directives and operators and the own id range.
 * It is no SecLang parser (Coraza in the edge cell is, `waf.config.set validateOnly`); nexusd rejects the same things on its own.
 */
final class SecLangGuard
{
    public const ID_MIN = 9000000;
    public const ID_MAX = 9999999;
    private const FORBIDDEN = ['include', 'includeoptional', 'secremoterules', 'secauditlog', 'secauditlogdir', 'secauditlogstoragedir', 'secauditlogrelevantstatus', 'secdatadir', 'sectmpdir', 'secuploaddir', 'secruleengine', 'secrulemoveid', 'secruleremovebyid', 'secruleremovebytag', 'secruleremovebymsg', 'secruleupdatetargetbyid', 'secrulescript'];

    /**
     * @return array{errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>, ruleIds: list<int>}
     */
    public static function check(string $secLang): array
    {
        $errors = [];
        $warnings = [];
        $ids = [];
        $lines = preg_split('/\R/', $secLang) ?: [];
        for ($n = 0; $n < count($lines); ++$n) {
            $start = $n + 1;
            $statement = trim($lines[$n]);
            while (str_ends_with($statement, '\\') && $n + 1 < count($lines)) { // line continuation
                $statement = rtrim(substr($statement, 0, -1)).' '.trim($lines[++$n]);
            }
            if ($statement === '' || $statement[0] === '#') {
                continue;
            }
            $directive = strtolower(strtok($statement, " \t") ?: '');
            if (in_array($directive, self::FORBIDDEN, true)) {
                $errors[] = ['line' => $start, 'code' => 'directive_forbidden', 'params' => ['directive' => $directive]];
                continue;
            }
            if (!str_starts_with($directive, 'sec')) {
                $errors[] = ['line' => $start, 'code' => 'syntax', 'params' => ['reason' => 'directive_unknown']];
                continue;
            }
            if (preg_match('/@inspectFile\b/i', $statement) === 1 || preg_match('/(?:^|[\s,"\'])exec\s*:/i', $statement) === 1 || preg_match('/@rsub\b[^"\']*(?:\bfile\b|\/etc\/|\.\.)/i', $statement) === 1) {
                $errors[] = ['line' => $start, 'code' => 'directive_forbidden', 'params' => ['directive' => 'file_or_exec']];
                continue;
            }
            if (in_array($directive, ['secrule', 'secaction'], true)) {
                if (preg_match('/(?:^|[\s,"\'])id\s*:\s*[\'"]?(\d+)/i', $statement, $m) !== 1) {
                    $errors[] = ['line' => $start, 'code' => 'syntax', 'params' => ['reason' => 'id_missing']];
                } elseif (($id = (int) $m[1]) < self::ID_MIN || $id > self::ID_MAX) {
                    $errors[] = ['line' => $start, 'code' => 'rule_id_conflict', 'params' => ['ruleId' => $id]];
                } else {
                    $ids[] = $id;
                }
            }
            if (preg_match('/\((?:[^()\\\\]|\\\\.)*[+*]\)[+*{]/', $statement) === 1) { // (a+)+: backtracking risk
                $warnings[] = ['line' => $start, 'code' => 'regex_risk'];
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings, 'ruleIds' => array_values(array_unique($ids))];
    }
}
