/** Mail hosting (customer view): the pure parts, testable without a browser. */

export type Ampel = 'green' | 'yellow' | 'red' | 'unknown'
export type MailTone = 'ok' | 'warn' | 'danger' | 'neutral' | 'info'

/** Share of the quota in use, 0..100 (rounded); an unknown or zero quota counts as 0 */
export function quotaPercent(used: number | null | undefined, quota: number | null | undefined): number {
  if (!quota || quota <= 0 || !used || used <= 0) return 0
  return Math.min(100, Math.round((used / quota) * 100))
}

/** Same thresholds as the shared Meter: warning from 75 %, danger from 90 % */
export function quotaTone(percent: number): 'ok' | 'warn' | 'danger' {
  return percent >= 90 ? 'danger' : percent >= 75 ? 'warn' : 'ok'
}

/** Traffic light -> badge tone */
export function ampelTone(a: Ampel | string | undefined | null): MailTone {
  return a === 'green' ? 'ok' : a === 'yellow' ? 'warn' : a === 'red' ? 'danger' : 'neutral'
}

/** The worst of several lights decides: red > yellow > unknown > green (an unknown check never shows as green) */
export function worstAmpel(list: (Ampel | string)[]): Ampel {
  if (list.includes('red')) return 'red'
  if (list.includes('yellow')) return 'yellow'
  if (list.length === 0 || list.includes('unknown')) return 'unknown'
  return 'green'
}

export function domainStatusTone(status: string): MailTone {
  if (status === 'active') return 'ok'
  if (status === 'provisioning') return 'info'
  if (status === 'degraded' || status === 'pending_deletion') return 'warn'
  if (status === 'error') return 'danger'
  return 'neutral'
}

export function mailboxStatusTone(status: string): MailTone {
  if (status === 'active') return 'ok'
  if (status === 'over_quota' || status === 'pending_deletion') return 'warn'
  if (status === 'blocked_abuse') return 'danger'
  return 'neutral'
}

export type SpamLevel = 'relaxed' | 'balanced' | 'strict' | 'custom'
export const SPAM_SCORE_MIN = 3
export const SPAM_SCORE_MAX = 30
/** Indicative thresholds of the templates (balanced = 15 as in the contract); only shown as a hint, the server decides */
const LEVEL_SCORE: Record<Exclude<SpamLevel, 'custom'>, number> = { relaxed: 20, balanced: 15, strict: 8 }

/** Score shown next to a spam level; `custom` uses the given score (clamped to 3..30) */
export function spamLevelScore(level: SpamLevel, custom?: number | null): number {
  if (level === 'custom') return clampSpamScore(custom ?? LEVEL_SCORE.balanced)
  return LEVEL_SCORE[level]
}

export function clampSpamScore(n: number): number {
  if (!Number.isFinite(n)) return LEVEL_SCORE.balanced
  return Math.min(SPAM_SCORE_MAX, Math.max(SPAM_SCORE_MIN, Math.round(n)))
}

export const LIST_MAX = 200
const ADDRESS = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]{2,}$/
const DOMAIN = /^(?:\*\.)?(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$/

/** Address or domain, as accepted in the allow and block lists */
export function isListEntry(s: string): boolean {
  return ADDRESS.test(s) || DOMAIN.test(s)
}

/** One entry per line (commas and semicolons also separate); trimmed, lower case, without duplicates */
export function parseEntries(text: string): string[] {
  const seen = new Set<string>()
  for (const raw of text.split(/[\n,;]+/)) {
    const v = raw.trim().toLowerCase()
    if (v) seen.add(v)
  }
  return [...seen]
}

/** Problems of an entry list: too many entries or entries that are neither address nor domain */
export function entryProblems(entries: string[], validator: (s: string) => boolean = isListEntry): { tooMany: boolean; invalid: string[] } {
  return { tooMany: entries.length > LIST_MAX, invalid: entries.filter((e) => !validator(e)) }
}

/** Local part of an address: letters, digits and . _ + - ; no leading, trailing or double dot; at most 64 characters */
export function isLocalPart(s: string): boolean {
  return s.length > 0 && s.length <= 64 && /^[A-Za-z0-9._+-]+$/.test(s) && !s.startsWith('.') && !s.endsWith('.') && !s.includes('..')
}

/** Source of an alias: a local part or `*` (catch-all) */
export function isAliasSource(s: string): boolean {
  return s === '*' || isLocalPart(s)
}

/** The QR code carries the autoconfiguration payload without a password: only a non-empty, reasonably short text is encoded */
export const QR_MAX_CHARS = 1200
export function qrInput(payload: string | null | undefined): string | null {
  if (typeof payload !== 'string') return null
  const v = payload.trim()
  // eslint-disable-next-line no-control-regex
  return v.length > 0 && v.length <= QR_MAX_CHARS && !/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/.test(v) ? v : null
}

/** Only an https address or the path /webmail/<token>/ of the edge is ever opened */
export function safeWebmailUrl(url: string | undefined | null): string | null {
  if (typeof url !== 'string') return null
  if (/^\/webmail\/[A-Za-z0-9_-]{16,}\/$/.test(url)) return url
  try {
    const u = new URL(url)
    return u.protocol === 'https:' && u.hostname.includes('.') && !u.username && !u.password ? u.href : null
  } catch { return null }
}

/** ISO date-time <-> value of an `<input type="datetime-local">` (local time, minutes) */
export function toLocalInput(iso: string | null | undefined): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
}
export function fromLocalInput(local: string): string | null {
  if (!local) return null
  const d = new Date(local)
  return Number.isNaN(d.getTime()) ? null : d.toISOString()
}

/** `{domain}` in a required DNS record is the domain itself */
export function fillDnsValue(value: string, domain: string): string {
  return value.replaceAll('{domain}', domain)
}

/** Example values for form fields (kept out of the message files: the at sign is syntax in vue-i18n messages) */
export const EXAMPLE = { address: 'anna.meier@beispiel.de', list: 'newsletter@beispiel.de' }
