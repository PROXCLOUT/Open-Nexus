import { i18n } from '@/i18n'

/** 1536 -> "1.5 KB"; null -> "–". Uses the active locale's number format. */
export function formatBytes(bytes: number | null | undefined): string {
  if (bytes == null) return '–'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let v = bytes
  let i = 0
  while (v >= 1024 && i < units.length - 1) { v /= 1024; i++ }
  return `${i18n.global.n(v, 'decimal')} ${units[i]}`
}

/** Compact token counts: 1_200_000 -> "1.2M". */
export function formatCount(value: number | null | undefined): string {
  return value == null ? '–' : i18n.global.n(value, 'compact')
}

export function formatDate(iso: string | null | undefined, style: 'short' | 'long' = 'long'): string {
  if (!iso || Number.isNaN(Date.parse(iso))) return '–'
  return i18n.global.d(new Date(iso), style)
}

/** Seconds -> "3d 4h" style (units are not translated: d/h/m are universal enough for uptime). */
export function formatUptime(seconds: number | null | undefined): string {
  if (seconds == null) return '–'
  const d = Math.floor(seconds / 86400)
  const h = Math.floor((seconds % 86400) / 3600)
  const m = Math.floor((seconds % 3600) / 60)
  return d > 0 ? `${d}d ${h}h` : h > 0 ? `${h}h ${m}m` : `${m}m`
}

/** Only in-app paths are followed; absolute URLs from the server are ignored. */
export function safeLink(link?: string | null): string | undefined {
  return link?.startsWith('/') && !link.startsWith('//') ? link : undefined
}

/** Translated text for an event/alert key with parameters; falls back to a readable form of the last key segment. */
export function eventText(key: string, params: Record<string, unknown> = {}): string {
  const { t, te, d } = i18n.global
  const p = { ...params }
  if (typeof p.start === 'string' && !Number.isNaN(Date.parse(p.start))) p.start = d(new Date(p.start), 'long')
  if (te(`events.${key}`)) return t(`events.${key}`, p)
  if (te(key)) return t(key, p)
  return humaniseKey(key) // never show a raw key
}

/** "cert.renewal_failed" -> "Cert: renewal failed": readable text for an event key nobody has translated yet (UX audit 2026-11-29). */
export function humaniseKey(key: string): string {
  const parts = key.split(/[.:/]/).filter(Boolean).slice(-2).map((s) => s.replace(/[_-]+/g, ' ').replace(/([a-z])([A-Z])/g, '$1 $2').trim().toLowerCase())
  const text = parts.join(': ')
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : key
}

/** Translated label for a job type (`service.deploy`), raw type if unknown. */
export function jobTypeLabel(type: string): string {
  const { t, te } = i18n.global
  return te(`job.type.${type}`) ? t(`job.type.${type}`) : type
}
