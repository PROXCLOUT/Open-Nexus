<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\Page;

/**
 * The built-in directory of OWASP CRS 4 rules a customer or operator can pick for an exception: metadata of the public rule set only
 * (id, category, paranoia level, severity, tags). Titles and explanations are keys (`waf.rule.<id>.title|explain`), the texts live in the UI.
 * A selection of the most relevant rules, not the complete set.
 */
final class RuleCatalog
{
    /** Categories of `waf.category.<…>` */
    public const CATEGORIES = ['sqli', 'xss', 'rce', 'lfi', 'rfi', 'protocol', 'scanner', 'php', 'java', 'session', 'other'];
    /** Categories whose critical rules form the group `critical`: an exception needs a narrow path */
    private const INJECTION = ['sqli', 'xss', 'rce', 'lfi', 'rfi', 'php', 'java'];
    /** Not an attack signature, but the blocking decision itself: excluding it would switch the protection off */
    private const DECISION = [949110, 959100];

    /** id => [category, paranoia, severity, tags] */
    private const RULES = [
        920100 => ['protocol', 1, 'warning', ['attack-protocol', 'paranoia-level/1']],
        920120 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        920160 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        920170 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        920180 => ['protocol', 1, 'warning', ['attack-protocol', 'paranoia-level/1']],
        920190 => ['protocol', 1, 'warning', ['attack-protocol', 'paranoia-level/1']],
        920220 => ['protocol', 1, 'warning', ['attack-protocol', 'paranoia-level/1']],
        920230 => ['protocol', 2, 'warning', ['attack-protocol', 'paranoia-level/2']],
        920270 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        920272 => ['protocol', 3, 'critical', ['attack-protocol', 'paranoia-level/3']],
        920280 => ['protocol', 1, 'warning', ['attack-protocol', 'paranoia-level/1']],
        920320 => ['protocol', 3, 'notice', ['attack-protocol', 'paranoia-level/3']],
        920330 => ['protocol', 4, 'notice', ['attack-protocol', 'paranoia-level/4']],
        920340 => ['protocol', 1, 'notice', ['attack-protocol', 'paranoia-level/1']],
        920350 => ['protocol', 1, 'warning', ['attack-protocol', 'paranoia-level/1']],
        920420 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        920440 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        920450 => ['protocol', 1, 'critical', ['attack-protocol', 'paranoia-level/1']],
        911100 => ['protocol', 1, 'critical', ['attack-generic', 'paranoia-level/1']],
        913100 => ['scanner', 1, 'critical', ['attack-reputation-scanner', 'paranoia-level/1']],
        913110 => ['scanner', 1, 'critical', ['attack-reputation-scanner', 'paranoia-level/1']],
        913120 => ['scanner', 1, 'critical', ['attack-reputation-scanner', 'paranoia-level/1']],
        930100 => ['lfi', 1, 'critical', ['attack-lfi', 'paranoia-level/1']],
        930110 => ['lfi', 1, 'critical', ['attack-lfi', 'paranoia-level/1']],
        930120 => ['lfi', 1, 'critical', ['attack-lfi', 'paranoia-level/1']],
        930130 => ['lfi', 1, 'critical', ['attack-lfi', 'paranoia-level/1']],
        931100 => ['rfi', 1, 'critical', ['attack-rfi', 'paranoia-level/1']],
        931110 => ['rfi', 1, 'critical', ['attack-rfi', 'paranoia-level/1']],
        931120 => ['rfi', 1, 'critical', ['attack-rfi', 'paranoia-level/1']],
        932100 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932110 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932120 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932130 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932150 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932160 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932170 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        932200 => ['rce', 2, 'critical', ['attack-rce', 'paranoia-level/2']],
        933100 => ['php', 1, 'critical', ['attack-injection-php', 'paranoia-level/1']],
        933110 => ['php', 1, 'critical', ['attack-injection-php', 'paranoia-level/1']],
        933120 => ['php', 1, 'critical', ['attack-injection-php', 'paranoia-level/1']],
        933150 => ['php', 1, 'critical', ['attack-injection-php', 'paranoia-level/1']],
        933160 => ['php', 1, 'critical', ['attack-injection-php', 'paranoia-level/1']],
        933170 => ['php', 1, 'critical', ['attack-injection-php', 'paranoia-level/1']],
        934100 => ['rce', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        934110 => ['other', 1, 'critical', ['attack-ssrf', 'paranoia-level/1']],
        941100 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941110 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941120 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941130 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941140 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941160 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941180 => ['xss', 1, 'critical', ['attack-xss', 'paranoia-level/1']],
        941310 => ['xss', 2, 'critical', ['attack-xss', 'paranoia-level/2']],
        942100 => ['sqli', 1, 'critical', ['attack-sqli', 'paranoia-level/1']],
        942110 => ['sqli', 2, 'critical', ['attack-sqli', 'paranoia-level/2']],
        942130 => ['sqli', 2, 'critical', ['attack-sqli', 'paranoia-level/2']],
        942140 => ['sqli', 1, 'critical', ['attack-sqli', 'paranoia-level/1']],
        942150 => ['sqli', 1, 'critical', ['attack-sqli', 'paranoia-level/1']],
        942160 => ['sqli', 1, 'critical', ['attack-sqli', 'paranoia-level/1']],
        942190 => ['sqli', 1, 'critical', ['attack-sqli', 'paranoia-level/1']],
        942200 => ['sqli', 2, 'critical', ['attack-sqli', 'paranoia-level/2']],
        942260 => ['sqli', 2, 'critical', ['attack-sqli', 'paranoia-level/2']],
        942270 => ['sqli', 1, 'critical', ['attack-sqli', 'paranoia-level/1']],
        942340 => ['sqli', 2, 'critical', ['attack-sqli', 'paranoia-level/2']],
        942370 => ['sqli', 2, 'critical', ['attack-sqli', 'paranoia-level/2']],
        942430 => ['sqli', 3, 'warning', ['attack-sqli', 'paranoia-level/3']],
        943100 => ['session', 1, 'critical', ['attack-fixation', 'paranoia-level/1']],
        944100 => ['java', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        944130 => ['java', 1, 'critical', ['attack-rce', 'paranoia-level/1']],
        944210 => ['java', 2, 'critical', ['attack-rce', 'paranoia-level/2']],
        949110 => ['other', 1, 'critical', ['anomaly-evaluation']],
        959100 => ['other', 1, 'critical', ['anomaly-evaluation']],
    ];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $out = [];
        foreach (self::RULES as $id => [$category, $paranoia, $severity, $tags]) {
            $out[] = ['id' => $id, 'titleKey' => "waf.rule.{$id}.title", 'explainKey' => "waf.rule.{$id}.explain", 'category' => $category, 'paranoia' => $paranoia, 'severity' => $severity, 'tags' => $tags];
        }

        return $out;
    }

    public static function count(): int
    {
        return count(self::RULES);
    }

    /** @return array{string, int, string, list<string>}|null */
    public static function find(int $id): ?array
    {
        return self::RULES[$id] ?? null;
    }

    public static function category(int $ruleId): string
    {
        return self::RULES[$ruleId][0] ?? 'other';
    }

    public static function severity(int $ruleId): string
    {
        return self::RULES[$ruleId][2] ?? 'warning';
    }

    /** Group `critical`: critical injection rules (RCE, SQL, script, file inclusion) and the blocking decision itself */
    public static function isCritical(int $ruleId): bool
    {
        $rule = self::RULES[$ruleId] ?? null;

        return in_array($ruleId, self::DECISION, true) || $rule !== null && $rule[2] === 'critical' && in_array($rule[0], self::INJECTION, true);
    }

    public static function tagIsCritical(string $tag): bool
    {
        return in_array($tag, ['attack-rce', 'attack-sqli', 'attack-xss', 'attack-lfi', 'attack-rfi', 'attack-injection-php', 'anomaly-evaluation'], true);
    }

    public static function rangeIsCritical(int $from, int $to): bool
    {
        foreach (array_keys(self::RULES) as $id) {
            if ($id >= $from && $id <= $to && self::isCritical($id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int> $disabled ids switched off server-wide (`settings.waf.disabledRuleIds`)
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public static function list(Page $page, ?string $category, ?int $paranoia, array $disabled): array
    {
        $items = array_values(array_filter(self::all(), static fn (array $r) => ($category === null || $r['category'] === $category) && ($paranoia === null || $r['paranoia'] === $paranoia)));
        $sort = $page->sortField(['id', 'paranoia'], 'id');
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => ($a[$field] <=> $b[$field]) ?: $a['id'] <=> $b['id']);
        str_starts_with($sort, '-') && $items = array_reverse($items);
        $items = array_map(static fn (array $r) => $r + ['enabled' => !in_array($r['id'], $disabled, true)], $items);

        return $page->slice($items, static fn (array $r) => $r['id'].' '.$r['category'].' '.implode(' ', $r['tags']));
    }
}
