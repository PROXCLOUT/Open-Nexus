import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import {
  DEFAULT_SAMPLES, canToggleRule, draftProblems, dryRunBody, emptyExclusion, exclusionFromEvent, exclusionInput, exclusionProblems, expiryProblem, foreignIds,
  maxDate, parseHeaders, reasonOk, settingsChanges, toDraft, toggledIds, timelineLabels, type WafSettings,
} from '../components/security/waf/wafUtils'

const SETTINGS: WafSettings = {
  version: 3, defaultMode: 'block', defaultParanoia: 1, minParanoia: 1, allowSiteOff: true, crsVersion: 'default', crsAutoUpdate: true,
  requestBodyLimitKb: 1024, uploadBodyLimitMb: 128, exclusionMaxDays: 90, anomalyThreshold: { inbound: 5, outbound: 4 }, eventRetentionDays: 30,
  spikeAlert: { enabled: true, factor: 5, minBlockedPerHour: 200 },
}
const NOW = Date.parse('2026-06-01T08:00:00Z')

describe('WAF settings', () => {
  it('sends an empty patch when nothing changed and only changed fields otherwise (nested stays nested)', () => {
    const d = toDraft(SETTINGS)
    expect(settingsChanges(SETTINGS, d)).toEqual({})
    d.defaultParanoia = '2'
    d.inbound = '7'
    d.spikeEnabled = false
    expect(settingsChanges(SETTINGS, d)).toEqual({ defaultParanoia: 2, anomalyThreshold: { inbound: 7 }, spikeAlert: { enabled: false } })
  })
  it('validates ranges and the floor', () => {
    const d = toDraft(SETTINGS)
    expect(draftProblems(d)).toEqual({})
    d.minParanoia = '3'
    expect(draftProblems(d)).toEqual({ defaultParanoia: 'floor' })
    d.exclusionMaxDays = '0'
    d.inbound = 'x'
    expect(draftProblems(d)).toMatchObject({ exclusionMaxDays: 'range', inbound: 'range' })
  })
})

describe('rule catalog', () => {
  it('never lets critical rules be switched off and keeps the id list sorted', () => {
    expect(canToggleRule({ severity: 'critical' })).toBe(false)
    expect(canToggleRule({ severity: 'warning' })).toBe(true)
    expect(toggledIds([942100], 930110, false)).toEqual([930110, 942100])
    expect(toggledIds([930110, 942100], 930110, true)).toEqual([942100])
  })
})

describe('exclusions', () => {
  it('requires a reason of at least 20 characters and an expiry within the maximum', () => {
    expect(reasonOk('zu kurz')).toBe(false)
    expect(reasonOk('  ' + 'x'.repeat(20) + '  ')).toBe(true)
    expect(expiryProblem('2026-05-31', 90, NOW)).toBe('past')
    expect(expiryProblem('2026-12-31', 90, NOW)).toBe('too_far')
    expect(expiryProblem(maxDate(90, NOW), 90, NOW)).toBeNull()
    expect(expiryProblem('', 90, NOW)).toBe('empty')
  })
  it('prefills the form from an event and builds the typed request body', () => {
    const f = exclusionFromEvent({ id: 'E1', ruleId: 942100, uri: '/wp-admin/post.php', domainId: 'D1' }, 90)
    expect(f).toMatchObject({ domainId: 'D1', ruleId: '942100', pathPrefix: '/wp-admin/post.php', fromEventId: 'E1' })
    f.reason = 'Der Editor sendet HTML beim Speichern.'
    f.expires = maxDate(30, NOW)
    expect(exclusionProblems(f, 90, false, NOW)).toEqual({})
    expect(exclusionInput(f)).toMatchObject({ ruleId: 942100, target: { pathPrefix: '/wp-admin/post.php' }, fromEventId: 'E1', reason: 'Der Editor sendet HTML beim Speichern.' })
  })
  it('flags missing or invalid input', () => {
    const f = { ...emptyExclusion(90), expires: maxDate(30, NOW) }
    const p = exclusionProblems(f, 90, true, NOW)
    expect(Object.keys(p).sort()).toEqual(['domainId', 'reason', 'ruleId'])
    f.kind = 'range'
    f.from = '5'
    f.to = '3'
    expect(exclusionProblems(f, 90, false, NOW).from).toBe('range')
  })
})

describe('own rules', () => {
  it('warns about ids outside 9000000-9999999', () => {
    expect(foreignIds('SecRule X "id:9000001,pass" \nSecRule Y "id:942100,pass"')).toEqual([942100])
    expect(foreignIds('SecAction "id:9999999"')).toEqual([])
  })
  it('builds the dry-run body (max 50, headers parsed)', () => {
    expect(parseHeaders('A: 1\nbroken\nB:2')).toEqual({ A: '1', B: '2' })
    const many = Array.from({ length: 60 }, () => ({ ...DEFAULT_SAMPLES[0] }))
    const body = dryRunBody('SecRule', many, 2, true)
    expect(body.samples).toHaveLength(50)
    expect(body).toMatchObject({ paranoia: 2, includeCrs: true })
  })
})

describe('chart labels', () => {
  it('uses hours for 24h and dates otherwise', () => {
    expect(timelineLabels([{ t: 'nope' }], '24h')).toEqual([''])
    expect(timelineLabels([{ t: '2026-06-01T08:00:00Z' }], '7d')[0]).toMatch(/^\d+\.\d+\.$/)
  })
})

describe('translations', () => {
  const dir = join(__dirname, '..')
  const parts = join(dir, 'i18n', 'parts')
  const de = JSON.parse(readFileSync(join(parts, 'secwaf.de.json'), 'utf8')) as Record<string, string>
  const walk = (d: string): string[] => readdirSync(d, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(join(d, e.name)) : [join(d, e.name)]))
  const sources = walk(join(dir, 'components', 'security')).filter((f) => /Waf|waf/.test(f) && /\.(vue|ts)$/.test(f))

  it('every literal secwaf key used in the sources exists', () => {
    const missing: string[] = []
    for (const f of sources) for (const m of readFileSync(f, 'utf8').matchAll(/'((?:secwaf|waf)\.[a-z_.]+[a-z_])'/g)) if (!(m[1] in de) && !/^waf\.(system\.)?(manage|read)$/.test(m[1])) missing.push(`${f}: ${m[1]}`)
    expect(missing).toEqual([])
  })
  it('covers every dynamic key family', () => {
    const need = [
      ...['allow', 'detect', 'block'].map((a) => `secwaf.action.${a}`),
      ...['blocked', 'detected', 'allowed_by_exclusion'].map((a) => `secwaf.ev.action.${a}`),
      ...['1h', '24h', '7d', '30d'].map((a) => `secwaf.ev.range.${a}`),
      ...['24h', '7d', '30d'].map((a) => `secwaf.range.${a}`),
      ...['off', 'detect', 'block'].map((a) => `secwaf.mode.${a}`),
      ...[1, 2, 3, 4].map((a) => `secwaf.paranoia.${a}`),
      ...['notice', 'warning', 'error', 'critical'].map((a) => `secwaf.severity.${a}`),
      ...['draft', 'validated', 'active', 'inactive'].map((a) => `secwaf.status.${a}`),
      ...['active', 'expired', 'disabled'].map((a) => `secwaf.exstatus.${a}`),
      ...['overview', 'catalog', 'rules', 'events', 'sites'].map((a) => `secwaf.sub.${a}`),
      ...['protected', 'detect_only', 'off'].flatMap((a) => [`secwaf.card.state.${a}`, `waf.card.${a}`]),
      ...['required', 'rule', 'range', 'tag', 'path', 'reason', 'empty', 'past', 'too_far'].map((a) => `secwaf.ex.err.${a}`),
      ...['rule', 'range', 'tag'].map((a) => `secwaf.ex.kind.${a}`),
      ...['none', 'ARGS', 'REQUEST_COOKIES', 'REQUEST_HEADERS'].map((a) => `secwaf.ex.var.${a}`),
      ...['detect', 'block'].map((a) => `secwaf.rules.mode.${a}`),
      ...['range', 'floor'].map((a) => `secwaf.set.err.${a}`),
      ...['paranoia', 'false_positive', 'mode', 'anomaly'].flatMap((a) => ['title', 'short', 'text'].map((p) => `secwaf.explain.${a}.${p}`)),
      ...['protection', 'crs', 'anomaly', 'limits', 'retention', 'spike'].flatMap((a) => ['title', 'text'].map((p) => `secwaf.g.${a}.${p}`)),
      ...['defaultMode', 'defaultParanoia', 'minParanoia', 'allowSiteOff', 'crsVersion', 'crsAutoUpdate', 'inbound', 'outbound', 'requestBodyLimitKb', 'uploadBodyLimitMb', 'exclusionMaxDays', 'eventRetentionDays', 'spikeEnabled', 'spikeFactor', 'spikeMin']
        .flatMap((a) => ['label', 'hint', 'help', 'example'].map((p) => `secwaf.f.${a}.${p}`)),
      ...['protocol', 'scanner', 'lfi', 'rfi', 'rce', 'php', 'xss', 'sqli', 'session', 'java', 'leakage', 'dos', 'generic'].flatMap((a) => [`secwaf.cat.${a}`, `secwaf.cat_explain.${a}`]),
      'plan.waf_rule_activate', 'plan.waf_observe_first', 'plan.waf_rule_delete', 'waf.below_floor', 'waf.off_not_allowed', 'waf.exclusion_too_broad', 'waf.rule_id_conflict', 'waf.rule_not_validated', 'waf.directive_forbidden', 'waf.apply_failed',
      'secwaf.site.from_server', 'secwaf.site.from_site',
    ]
    expect(need.filter((k) => !(k in de))).toEqual([])
  })
})
