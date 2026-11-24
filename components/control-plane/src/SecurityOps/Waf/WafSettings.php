<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\SecurityOps\SectionSettings;
use App\System\Settings;

/** Section `waf` of the global settings (`SettingsWaf`): defaults, rules and the read-only facts about the installed rule set. */
final readonly class WafSettings
{
    /** Core Rule Set and Coraza as shipped with this release; `waf.config.set` reports the real ones and they replace these */
    public const CRS_VERSION = '4.10.0';
    public const CORAZA_VERSION = '3.3.3';
    /** Versions a website may pick besides `default` */
    public const AVAILABLE_CRS = ['4.10.0', '4.9.0'];

    private const DEFAULTS = [
        'disabledRuleIds' => [],
        'defaultMode' => 'block',
        'defaultParanoia' => 1,
        'minParanoia' => 1,
        'allowSiteOff' => true,
        'crsVersion' => 'default',
        'crsAutoUpdate' => true,
        'requestBodyLimitKb' => 1024,
        'uploadBodyLimitMb' => 128,
        'exclusionMaxDays' => 90,
        'anomalyThreshold' => ['inbound' => 5, 'outbound' => 4],
        'eventRetentionDays' => 30,
        'spikeAlert' => ['enabled' => true, 'factor' => 5, 'minBlockedPerHour' => 200],
    ];

    public function __construct(private Settings $settings)
    {
    }

    public function section(): SectionSettings
    {
        return new SectionSettings($this->settings, 'waf', self::DEFAULTS, [
            'version' => ['readonly'], 'installedCrsVersion' => ['readonly'], 'corazaVersion' => ['readonly'], 'ruleCount' => ['readonly'],
            'disabledRuleIds' => ['list', static fn (mixed $v) => is_int($v) && $v >= 1 && $v <= 999999999, 500],
            'defaultMode' => ['enum', ['detect', 'block']],
            'defaultParanoia' => ['int', 1, 4],
            'minParanoia' => ['int', 1, 4],
            'allowSiteOff' => ['bool'],
            'crsVersion' => ['enum', ['default', ...self::AVAILABLE_CRS]],
            'crsAutoUpdate' => ['bool'],
            'requestBodyLimitKb' => ['int', 16, 131072],
            'uploadBodyLimitMb' => ['int', 1, 2048],
            'exclusionMaxDays' => ['int', 1, 365],
            'anomalyThreshold.inbound' => ['int', 1, 100],
            'anomalyThreshold.outbound' => ['int', 1, 100],
            'eventRetentionDays' => ['int', 1, 365],
            'spikeAlert.enabled' => ['bool'],
            'spikeAlert.factor' => ['number', 1.5, 100],
            'spikeAlert.minBlockedPerHour' => ['int', 1, 10000000],
        ]);
    }

    /** @return array<string, mixed> `SettingsWaf` including the read-only facts */
    public function view(): array
    {
        $view = $this->section()->get();
        $state = $this->section()->raw('_state', []);
        unset($view['_state']);

        return $view + [
            'installedCrsVersion' => $state['crsVersion'] ?? self::CRS_VERSION,
            'corazaVersion' => $state['corazaVersion'] ?? self::CORAZA_VERSION,
            'ruleCount' => $state['ruleCount'] ?? RuleCatalog::count(),
        ];
    }

    /** What `waf.config.set` reported at the last load (core version, number of rules) */
    public function remember(array $result): void
    {
        $state = array_filter([
            'crsVersion' => is_string($result['crsVersion'] ?? null) ? $result['crsVersion'] : null,
            'corazaVersion' => is_string($result['coreVersion'] ?? null) ? $result['coreVersion'] : null,
            'ruleCount' => is_int($result['ruleCount'] ?? null) ? $result['ruleCount'] : null,
        ], static fn (mixed $v) => $v !== null);
        $state === [] || $this->section()->put('_state', $state + ($this->section()->raw('_state', []) ?: []));
    }

    public function int(string $path): int
    {
        return (int) $this->section()->raw($path);
    }

    public function bool(string $path): bool
    {
        return (bool) $this->section()->raw($path);
    }

    /** @return list<int> */
    public function disabledRuleIds(): array
    {
        return array_values(array_map('intval', (array) $this->section()->raw('disabledRuleIds', [])));
    }

    /** @return string the installed version when the setting says `default` */
    public function resolveCrs(string $choice): string
    {
        return $choice === 'default' ? (string) $this->view()['installedCrsVersion'] : $choice;
    }
}
