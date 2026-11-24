/** Reine Logik der Mail-Betreiberansicht (Warteschlange, Einstellungen, Spam-Statistik). */

export const QUEUE_REASONS = [
  'connection_timed_out', 'connection_refused', 'host_not_found', 'greylisted', 'blocked_by_recipient',
  'mailbox_full', 'rate_limited', 'tls_failed', 'relay_denied', 'unknown_user', 'spam_suspected',
] as const

/** Schluessel der Uebersetzung fuer einen Kurzcode; Codes ohne Eintrag liefern null. */
export function reasonKey(code: string | null | undefined): string | null {
  if (!code) return null
  return (QUEUE_REASONS as readonly string[]).includes(code) ? `mailadmin.reason.${code}` : null
}

/** Text zu einem Kurzcode: Uebersetzung, sonst der Code selbst, leer als Strich. */
export function reasonLabel(code: string | null | undefined, translate: (key: string) => string): string {
  if (!code) return '–'
  const key = reasonKey(code)
  return key ? translate(key) : code
}

/** Bytes als "1,5 KB" (Dezimalzeichen nach Sprache). */
export function formatSize(bytes: number | null | undefined, locale = 'de'): string {
  if (bytes == null || !Number.isFinite(bytes) || bytes < 0) return '–'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let v = bytes
  let i = 0
  while (v >= 1024 && i < units.length - 1) { v /= 1024; i++ }
  const digits = i === 0 ? 0 : v >= 100 ? 0 : 1
  return `${new Intl.NumberFormat(locale, { maximumFractionDigits: digits, minimumFractionDigits: 0 }).format(v)} ${units[i]}`
}

export interface AgePart { unit: 's' | 'm' | 'h' | 'd'; value: number }

/** Alter in der groessten sinnvollen Einheit. */
export function ageParts(seconds: number | null | undefined): AgePart | null {
  if (seconds == null || !Number.isFinite(seconds) || seconds < 0) return null
  if (seconds < 60) return { unit: 's', value: Math.floor(seconds) }
  if (seconds < 3600) return { unit: 'm', value: Math.floor(seconds / 60) }
  if (seconds < 86400) return { unit: 'h', value: Math.floor(seconds / 3600) }
  return { unit: 'd', value: Math.floor(seconds / 86400) }
}

/** Menschenlesbares Alter; `units` liefert die Einheitentexte der Sprache. */
export function formatAge(seconds: number | null | undefined, units: Record<AgePart['unit'], string>): string {
  const p = ageParts(seconds)
  return p ? `${p.value} ${units[p.unit]}` : '–'
}

/** Nur geaenderte Felder (Objekte rekursiv verglichen). */
export function changedFields(original: Record<string, unknown>, draft: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  for (const key of Object.keys(draft)) {
    const a = original[key]
    const b = draft[key]
    if (b && typeof b === 'object' && !Array.isArray(b) && a && typeof a === 'object' && !Array.isArray(a)) {
      const sub = changedFields(a as Record<string, unknown>, b as Record<string, unknown>)
      if (Object.keys(sub).length) out[key] = sub
    } else if (JSON.stringify(a ?? null) !== JSON.stringify(b ?? null)) {
      out[key] = b
    }
  }
  return out
}

/** Update-Koerper fuer PATCH /mail/settings; null, wenn es nichts zu speichern gibt. */
export function settingsPatch(original: Record<string, unknown>, draft: Record<string, unknown>, version: number): (Record<string, unknown> & { version: number }) | null {
  const diff = changedFields(original, draft)
  return Object.keys(diff).length ? { ...diff, version } : null
}

export interface SpamDay { date: string; ham: number; spam: number; virus: number }
export interface SpamTotals { ham: number; spam: number; virus: number; total: number }

export function spamTotals(days: SpamDay[]): SpamTotals {
  const t = { ham: 0, spam: 0, virus: 0, total: 0 }
  for (const d of days) { t.ham += d.ham; t.spam += d.spam; t.virus += d.virus }
  t.total = t.ham + t.spam + t.virus
  return t
}

/** Anteil in Prozent (eine Nachkommastelle); 0 ohne Verkehr. */
export function sharePercent(part: number, total: number): number {
  if (!total || total <= 0) return 0
  return Math.round((part / total) * 1000) / 10
}

/** Hoechste Tagessumme; Skalierung der Saeulen. */
export function maxDayTotal(days: SpamDay[]): number {
  return days.reduce((m, d) => Math.max(m, d.ham + d.spam + d.virus), 0)
}

/** Hostname grob pruefen. */
export function isHostname(v: string): boolean {
  return /^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i.test(v.trim())
}
