import { i18n } from '@/i18n'

/** Pure helpers of the intrusion prevention area: durations ("10 Minuten"), IP/CIDR checks, display texts. */

const UNIT_SECONDS = { s: 1, m: 60, h: 3600, d: 86400, w: 604800 } as const
type Unit = keyof typeof UNIT_SECONDS

/** Unit words of the four languages. */
const UNIT_WORDS: [Unit, RegExp][] = [
  ['w', /^(w|wo|woche|wochen|week|weeks|semaine|semaines|semana|semanas)$/],
  ['d', /^(d|t|tag|tage|tagen|day|days|j|jour|jours|dia|dias|día|días)$/],
  ['h', /^(h|std|stunde|stunden|hour|hours|hr|heure|heures|hora|horas)$/],
  ['m', /^(m|min|mins|minute|minuten|minutes|mn)$/],
  ['s', /^(s|sek|sekunde|sekunden|sec|secs|second|seconds|seconde|secondes|seg|segundo|segundos)$/],
]

/**
 * "10 Minuten", "2h", "1 Tag 12 Std", "90" (plain number = seconds) -> seconds; `null` when not understood.
 * Several parts add up ("1h 30m").
 */
export function parseDuration(input: string): number | null {
  const text = input.trim().toLowerCase().replace(/\./g, '')
  if (!text) return null
  if (/^\d+$/.test(text)) return Number(text)
  let total = 0
  let rest = text
  const part = /^(\d+(?:[.,]\d+)?)\s*([a-zäéíû]+)\s*(?:und|et|y|and|,)?\s*/
  while (rest) {
    const m = part.exec(rest)
    if (!m) return null
    const unit = UNIT_WORDS.find(([, re]) => re.test(m[2]))?.[0]
    if (!unit) return null
    total += Number(m[1].replace(',', '.')) * UNIT_SECONDS[unit]
    rest = rest.slice(m[0].length)
  }
  return Math.round(total)
}

/** 5400 -> "1 Std. 30 Min." (the two largest non-zero units). */
export function formatDuration(seconds: number | null | undefined): string {
  if (seconds == null || !Number.isFinite(seconds)) return '–'
  const t = i18n.global.t
  let rest = Math.max(0, Math.round(seconds))
  if (rest === 0) return `0 ${t('secips.unit.s')}`
  const parts: string[] = []
  for (const [size, key] of [[86400, 'd'], [3600, 'h'], [60, 'min'], [1, 's']] as const) {
    const n = Math.floor(rest / size)
    rest -= n * size
    if (n > 0 && parts.length < 2) parts.push(`${n} ${t(`secips.unit.${key}`)}`)
  }
  return parts.join(' ')
}

/** Time left until `iso` in seconds (negative when over). */
export function secondsLeft(iso: string, now = Date.now()): number {
  return Math.round((Date.parse(iso) - now) / 1000)
}

// ---------------------------------------------------------------- IP / CIDR

export interface Target { family: 4 | 6; bytes: number[]; prefix: number; hasPrefix: boolean }

function parseV4(s: string): number[] | null {
  const m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(s)
  if (!m) return null
  const b = m.slice(1).map(Number)
  return b.every((x) => x <= 255) ? b : null
}

function parseV6(s: string): number[] | null {
  if (!/^[0-9a-f:.]+$/i.test(s) || s.split('::').length > 2) return null
  let tail: number[] = []
  let text = s
  const v4 = /(\d+\.\d+\.\d+\.\d+)$/.exec(s)
  if (v4) {
    const b = parseV4(v4[1])
    if (!b) return null
    tail = b
    text = s.slice(0, s.length - v4[1].length) + '0:0'
  }
  const [head, back] = text.split('::')
  const groups = (x: string | undefined) => (x ? x.split(':') : [])
  const h = groups(head)
  const k = groups(back)
  const compressed = text.includes('::')
  const missing = 8 - h.length - k.length
  if (compressed ? missing < 1 : h.length !== 8) return null
  const all = compressed ? [...h, ...Array<string>(missing).fill('0'), ...k] : h
  if (!all.every((g) => /^[0-9a-f]{1,4}$/i.test(g))) return null
  const bytes = all.flatMap((g) => { const n = parseInt(g, 16); return [n >> 8, n & 255] })
  if (tail.length) bytes.splice(12, 4, ...tail)
  return bytes
}

/** "203.0.113.7", "203.0.113.0/24", "2001:db8::/48" -> parsed target, `null` when not an address. */
export function parseTarget(input: string): Target | null {
  const [addr, pre, extra] = input.trim().split('/')
  if (extra !== undefined || !addr) return null
  const v4 = parseV4(addr)
  const bytes = v4 ?? parseV6(addr)
  if (!bytes) return null
  const family = v4 ? 4 : 6
  const max = family === 4 ? 32 : 128
  if (pre !== undefined && !/^\d{1,3}$/.test(pre)) return null
  const prefix = pre === undefined ? max : Number(pre)
  if (prefix > max) return null
  return { family, bytes, prefix, hasPrefix: pre !== undefined }
}

/** True when the first `bits` bits of both addresses are equal. */
function sameBits(a: number[], b: number[], bits: number): boolean {
  for (let i = 0; i < bits; i++) {
    const m = 0x80 >> (i % 8)
    if ((a[i >> 3] & m) !== (b[i >> 3] & m)) return false
  }
  return true
}

/** The two targets share addresses (one contains the other). */
export function overlaps(a: Target, b: Target): boolean {
  return a.family === b.family && sameBits(a.bytes, b.bytes, Math.min(a.prefix, b.prefix))
}

/** Private, loopback, link-local or unspecified addresses: never banned from outside. */
export function isPrivate(t: Target): boolean {
  const nets = t.family === 4
    ? ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '169.254.0.0/16', '0.0.0.0/8']
    : ['::1/128', '::/128', 'fe80::/10', 'fc00::/7']
  return nets.some((n) => { const net = parseTarget(n) as Target; return overlaps(net, t) })
}

/** Smallest allowed prefix for banning ranges: /16 (IPv4), /48 (IPv6). */
export const MIN_BAN_PREFIX = { 4: 16, 6: 48 } as const
/** Smallest prefix the allowlist accepts: /16 (IPv4), /32 (IPv6). */
export const MIN_TRUST_PREFIX = { 4: 16, 6: 32 } as const
/** Ranges larger than /24 (IPv4) or /48 (IPv6) make the allowlist dialog warn. */
export const WIDE_TRUST_PREFIX = { 4: 24, 6: 48 } as const

export type BanProblem = 'invalid' | 'range_too_large' | 'own_ip' | 'allowlisted' | 'private' | null

/** Client-side mirror of the server's `ips.target_protected` rules; the server stays the authority. */
export function banProblem(input: string, yourIp: string | null | undefined, allowlist: string[]): BanProblem {
  const t = parseTarget(input)
  if (!t) return 'invalid'
  if (t.prefix < MIN_BAN_PREFIX[t.family]) return 'range_too_large'
  const mine = yourIp ? parseTarget(yourIp) : null
  if (mine && overlaps(mine, t)) return 'own_ip'
  if (isPrivate(t)) return 'private'
  for (const c of allowlist) { const a = parseTarget(c); if (a && overlaps(a, t)) return 'allowlisted' }
  return null
}

export type TrustProblem = 'invalid' | 'range_too_large' | 'wide' | null

/** Allowlist entries: blocked beyond the minimum range, warned when wide. */
export function trustProblem(input: string): TrustProblem {
  const t = parseTarget(input)
  if (!t) return 'invalid'
  if (t.prefix < MIN_TRUST_PREFIX[t.family]) return 'range_too_large'
  return t.prefix < WIDE_TRUST_PREFIX[t.family] ? 'wide' : null
}

/** "DE" -> flag emoji; anything else -> empty string. */
export function flag(country: string | null | undefined): string {
  if (!country || !/^[A-Za-z]{2}$/.test(country)) return ''
  return String.fromCodePoint(...[...country.toUpperCase()].map((c) => 0x1f1e6 + c.charCodeAt(0) - 65))
}

const safeId = (id: string) => id.replace(/[^a-z0-9_-]/gi, '_')

/** Jail/scenario display name: `secips.jail.<id>`, then the server's `titleKey`, then the raw text. */
export function jailName(id: string, titleKey: string | undefined): string {
  const { t, te } = i18n.global
  if (te(`secips.jail.${safeId(id)}`)) return t(`secips.jail.${safeId(id)}`)
  if (titleKey && te(titleKey)) return t(titleKey)
  return titleKey || id
}

/** Short explanation of a known jail (empty when unknown). */
export function jailHelp(id: string): string {
  const { t, te } = i18n.global
  return te(`secips.jail_help.${safeId(id)}`) ? t(`secips.jail_help.${safeId(id)}`) : ''
}
