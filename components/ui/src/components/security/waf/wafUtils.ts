import type { S } from '@/api/types'

/** Pure helpers of the WAF area (kept free of Vue so they are easy to test). */

export type WafSettings = S['SettingsWaf']
export const RANGES = ['24h', '7d', '30d'] as const
export type Range = (typeof RANGES)[number]
export const MIN_REASON = 20
export const OWN_RULE_MIN = 9000000
export const OWN_RULE_MAX = 9999999

/** Editable form state of the global settings: plain strings for inputs, booleans for switches. */
export interface SettingsDraft {
  defaultMode: string; defaultParanoia: string; minParanoia: string; allowSiteOff: boolean
  crsVersion: string; crsAutoUpdate: boolean
  inbound: string; outbound: string
  requestBodyLimitKb: string; uploadBodyLimitMb: string
  exclusionMaxDays: string; eventRetentionDays: string
  spikeEnabled: boolean; spikeFactor: string; spikeMin: string
}

export function toDraft(s: WafSettings): SettingsDraft {
  return {
    defaultMode: s.defaultMode, defaultParanoia: String(s.defaultParanoia), minParanoia: String(s.minParanoia), allowSiteOff: s.allowSiteOff,
    crsVersion: s.crsVersion, crsAutoUpdate: s.crsAutoUpdate,
    inbound: String(s.anomalyThreshold?.inbound ?? 5), outbound: String(s.anomalyThreshold?.outbound ?? 4),
    requestBodyLimitKb: String(s.requestBodyLimitKb), uploadBodyLimitMb: String(s.uploadBodyLimitMb),
    exclusionMaxDays: String(s.exclusionMaxDays), eventRetentionDays: String(s.eventRetentionDays),
    spikeEnabled: s.spikeAlert?.enabled ?? true, spikeFactor: String(s.spikeAlert?.factor ?? 5), spikeMin: String(s.spikeAlert?.minBlockedPerHour ?? 200),
  }
}

const INT_RANGES: Record<string, [number, number]> = {
  defaultParanoia: [1, 4], minParanoia: [1, 4], inbound: [1, 1000], outbound: [1, 1000],
  requestBodyLimitKb: [1, 1048576], uploadBodyLimitMb: [1, 10240], exclusionMaxDays: [1, 365], eventRetentionDays: [1, 3650], spikeFactor: [1, 1000], spikeMin: [1, 1000000],
}

/** Field -> problem code (`range`, `floor`); empty object = valid. */
export function draftProblems(d: SettingsDraft): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [k, [lo, hi]] of Object.entries(INT_RANGES)) {
    const raw = (d as unknown as Record<string, string>)[k]
    const n = Number(raw)
    if (raw.trim() === '' || !Number.isInteger(n) || n < lo || n > hi) out[k] = 'range'
  }
  if (!out.defaultParanoia && !out.minParanoia && Number(d.defaultParanoia) < Number(d.minParanoia)) out.defaultParanoia = 'floor'
  if (d.crsVersion.trim() === '') out.crsVersion = 'range'
  return out
}

/** Merge patch with only the changed fields (nested objects stay nested); `{}` when nothing changed. */
export function settingsChanges(orig: WafSettings, d: SettingsDraft): Record<string, unknown> {
  const o = toDraft(orig)
  const num = (v: string) => Number(v)
  const out: Record<string, unknown> = {}
  if (d.defaultMode !== o.defaultMode) out.defaultMode = d.defaultMode
  if (d.defaultParanoia !== o.defaultParanoia) out.defaultParanoia = num(d.defaultParanoia)
  if (d.minParanoia !== o.minParanoia) out.minParanoia = num(d.minParanoia)
  if (d.allowSiteOff !== o.allowSiteOff) out.allowSiteOff = d.allowSiteOff
  if (d.crsVersion.trim() !== o.crsVersion) out.crsVersion = d.crsVersion.trim()
  if (d.crsAutoUpdate !== o.crsAutoUpdate) out.crsAutoUpdate = d.crsAutoUpdate
  for (const k of ['requestBodyLimitKb', 'uploadBodyLimitMb', 'exclusionMaxDays', 'eventRetentionDays'] as const) if (d[k] !== o[k]) out[k] = num(d[k])
  const anomaly: Record<string, number> = {}
  if (d.inbound !== o.inbound) anomaly.inbound = num(d.inbound)
  if (d.outbound !== o.outbound) anomaly.outbound = num(d.outbound)
  if (Object.keys(anomaly).length) out.anomalyThreshold = anomaly
  const spike: Record<string, unknown> = {}
  if (d.spikeEnabled !== o.spikeEnabled) spike.enabled = d.spikeEnabled
  if (d.spikeFactor !== o.spikeFactor) spike.factor = num(d.spikeFactor)
  if (d.spikeMin !== o.spikeMin) spike.minBlockedPerHour = num(d.spikeMin)
  if (Object.keys(spike).length) out.spikeAlert = spike
  return out
}

/** Rules with severity `critical` can never be switched off server-wide. */
export const canToggleRule = (item: { severity: string }): boolean => item.severity !== 'critical'

/** `disabledRuleIds` after switching one rule; keeps the list sorted and free of duplicates. */
export function toggledIds(disabled: number[], id: number, enabled: boolean): number[] {
  const set = new Set(disabled)
  if (enabled) set.delete(id)
  else set.add(id)
  return [...set].sort((a, b) => a - b)
}

/** Title of a rule: its own i18n key if translated, else the translated category, else the raw category. */
export function ruleTitle(item: { titleKey: string; category: string }, te: (k: string) => boolean, t: (k: string) => string): string {
  if (te(item.titleKey)) return t(item.titleKey)
  const cat = `secwaf.cat.${item.category}`
  return te(cat) ? t(cat) : item.category
}

export const reasonOk = (reason: string): boolean => reason.trim().length >= MIN_REASON

const DAY = 86_400_000
/** Expiry dates are sent as noon UTC of the chosen day: in the future for "tomorrow", never beyond the maximum for the last allowed day. */
export const expiryIso = (date: string): string => `${date}T12:00:00Z`
const ymd = (ms: number): string => new Date(ms).toISOString().slice(0, 10)
export function minDate(now = Date.now()): string { return ymd(now + DAY) }
/** Latest selectable day: the last whose noon-UTC timestamp is still within `maxDays` from now. */
export function maxDate(maxDays: number, now = Date.now()): string {
  const limit = now + maxDays * DAY
  const day = ymd(limit)
  return Date.parse(expiryIso(day)) <= limit ? day : ymd(limit - DAY)
}
export function expiryProblem(date: string, maxDays: number, now = Date.now()): 'empty' | 'past' | 'too_far' | null {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return 'empty'
  const ts = Date.parse(expiryIso(date))
  if (Number.isNaN(ts)) return 'empty'
  if (ts <= now) return 'past'
  return ts > now + maxDays * DAY ? 'too_far' : null
}
export const defaultExpiry = (maxDays: number, now = Date.now()): string => maxDate(Math.min(maxDays, 30), now)

export interface ExclusionForm {
  domainId: string; kind: 'rule' | 'range' | 'tag'; ruleId: string; from: string; to: string; tag: string
  pathPrefix: string; variable: string; name: string; reason: string; expires: string; fromEventId?: string
}

export function emptyExclusion(maxDays: number, domainId = ''): ExclusionForm {
  return { domainId, kind: 'rule', ruleId: '', from: '', to: '', tag: '', pathPrefix: '', variable: '', name: '', reason: '', expires: defaultExpiry(maxDays) }
}

/** "Aus Ereignis ausnehmen": rule, path and site come from the event. */
export function exclusionFromEvent(ev: Pick<S['WafEvent'], 'id' | 'ruleId' | 'uri' | 'domainId'>, maxDays: number): ExclusionForm {
  return { ...emptyExclusion(maxDays, ev.domainId), ruleId: String(ev.ruleId), pathPrefix: ev.uri ?? '', fromEventId: ev.id }
}

/** Typed request body; the server turns it into `ctl:ruleRemove…`, the UI never produces SecLang. */
export function exclusionInput(f: ExclusionForm): S['WafExclusionInput'] {
  const body: S['WafExclusionInput'] = { reason: f.reason.trim(), expiresAt: expiryIso(f.expires) }
  if (f.kind === 'rule') body.ruleId = Number(f.ruleId)
  else if (f.kind === 'range') body.ruleIdRange = { from: Number(f.from), to: Number(f.to) }
  else body.ruleTag = f.tag.trim()
  const target: NonNullable<S['WafExclusionInput']['target']> = {}
  if (f.pathPrefix.trim()) target.pathPrefix = f.pathPrefix.trim()
  if (f.variable) { target.variable = f.variable as 'ARGS'; target.name = f.name.trim() || null }
  if (Object.keys(target).length) body.target = target
  if (f.fromEventId) body.fromEventId = f.fromEventId
  return body
}

/** Field -> problem code for the exclusion dialog. */
export function exclusionProblems(f: ExclusionForm, maxDays: number, needsDomain: boolean, now = Date.now()): Record<string, string> {
  const out: Record<string, string> = {}
  if (needsDomain && !f.domainId) out.domainId = 'required'
  const isId = (v: string) => /^\d{1,9}$/.test(v.trim()) && Number(v) > 0
  if (f.kind === 'rule' && !isId(f.ruleId)) out.ruleId = 'rule'
  if (f.kind === 'range' && (!isId(f.from) || !isId(f.to) || Number(f.from) > Number(f.to))) out.from = 'range'
  if (f.kind === 'tag' && !/^[a-z0-9][a-z0-9_./-]*$/i.test(f.tag.trim())) out.tag = 'tag'
  if (f.pathPrefix.trim() && !f.pathPrefix.trim().startsWith('/')) out.pathPrefix = 'path'
  if (f.variable && !f.name.trim()) out.name = 'required'
  if (!reasonOk(f.reason)) out.reason = 'reason'
  const e = expiryProblem(f.expires, maxDays, now)
  if (e) out.expires = e
  return out
}

/** Ids found in the SecLang text outside 9000000-9999999: warned about before the server refuses them. */
export function foreignIds(secLang: string): number[] {
  const ids = [...secLang.matchAll(/\bid\s*:\s*'?(\d+)'?/gi)].map((m) => Number(m[1]))
  return [...new Set(ids.filter((n) => n < OWN_RULE_MIN || n > OWN_RULE_MAX))]
}

export const RULE_TEMPLATE = `# Example: log requests to /geheim/ (detection only)
SecRule REQUEST_URI "@beginsWith /geheim/" \\
    "id:9000001,phase:1,pass,log,msg:'Access to /geheim/'"
`

export interface Sample { label: string; method: S['WafDryRunSample']['method']; path: string; headers: string; body: string }
export const DEFAULT_SAMPLES: Sample[] = [
  { label: 'harmless', method: 'GET', path: '/index.html?page=2', headers: '', body: '' },
  { label: 'sqli', method: 'GET', path: "/products?id=1' OR '1'='1", headers: '', body: '' },
  { label: 'xss', method: 'POST', path: '/contact', headers: 'Content-Type: application/x-www-form-urlencoded', body: 'name=<script>alert(1)</script>' },
]

/** Header text ("Name: value" per line) to the object the API wants; invalid lines are skipped. */
export function parseHeaders(text: string): Record<string, string> {
  const out: Record<string, string> = {}
  for (const line of text.split('\n')) {
    const i = line.indexOf(':')
    if (i > 0 && line.slice(0, i).trim()) out[line.slice(0, i).trim()] = line.slice(i + 1).trim()
  }
  return out
}

export function dryRunBody(secLang: string, samples: Sample[], paranoia: number, includeCrs: boolean): S['WafRuleDryRunRequest'] {
  return {
    secLang, paranoia, includeCrs,
    samples: samples.slice(0, 50).map((s) => ({
      method: s.method, path: s.path.trim(), label: s.label.trim() || null, headers: parseHeaders(s.headers), body: s.body || null,
    })),
  }
}

/** Timeline labels: hour of day for 24h, day.month otherwise. */
export function timelineLabels(timeline: { t: string }[], range: Range): string[] {
  return timeline.map((p) => {
    const d = new Date(p.t)
    if (Number.isNaN(d.getTime())) return ''
    return range === '24h' ? `${String(d.getHours()).padStart(2, '0')}:00` : `${d.getDate()}.${d.getMonth() + 1}.`
  })
}

/** Plain-text domain lookup used by event and site tables. */
export const hostOf = (domains: { id: string; hostname: string }[], id: string): string => domains.find((d) => d.id === id)?.hostname ?? id
