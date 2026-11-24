/** Temporary addresses (ADR-0019): `<name>.<server domain>`, one DNS label. The server has the last word; this only previews and validates early. */

const ADJECTIVES = ['amber', 'bold', 'brave', 'bright', 'calm', 'clever', 'cosmic', 'crisp', 'eager', 'fancy', 'gentle', 'golden', 'happy', 'jolly', 'keen', 'lively', 'lucky', 'mellow', 'mighty', 'misty', 'noble', 'nimble', 'quick', 'quiet', 'rapid', 'shiny', 'silent', 'sunny', 'swift', 'tidy', 'vivid', 'warm', 'wild', 'wise', 'blue', 'green', 'red', 'silver', 'violet', 'coral']
const ANIMALS = ['badger', 'bear', 'beaver', 'bison', 'cat', 'crane', 'crow', 'deer', 'dolphin', 'eagle', 'falcon', 'finch', 'fox', 'frog', 'gecko', 'hare', 'hawk', 'heron', 'koala', 'lark', 'lemur', 'lion', 'lynx', 'otter', 'owl', 'panda', 'puffin', 'rabbit', 'raven', 'robin', 'seal', 'swan', 'tiger', 'turtle', 'whale', 'wolf', 'zebra']

/** Names nobody may take (mirrors the server list) */
export const RESERVED_LABELS = ['www', 'mail', 'smtp', 'imap', 'ftp', 'ssh', 'ns', 'dns', 'admin', 'panel', 'api', 'app', 'apps', 'root', 'support', 'help', 'status', 'login', 'auth', 'billing', 'secure', 'cdn', 'edge', 'webmail', 'dashboard', 'console', 'portal', 'staging', 'test', 'dev']
export const LABEL_MIN = 3
export const LABEL_MAX = 40

/** A readable random name like `blue-fox-4f2a` (preview; the server generates the real one when no label is sent). */
export function randomLabel(rng: () => number = Math.random): string {
  const pick = <T,>(list: T[]) => list[Math.floor(rng() * list.length)]
  const hex = Math.floor(rng() * 0x10000).toString(16).padStart(4, '0')
  return `${pick(ADJECTIVES)}-${pick(ANIMALS)}-${hex}`
}

export type LabelProblem = 'empty' | 'too_short' | 'too_long' | 'invalid' | 'reserved'

/** Why a chosen name is not acceptable, or null: one label, lower case letters, digits and hyphens, starts with a letter, no trailing or double hyphen. */
export function labelProblem(label: string): LabelProblem | null {
  if (!label) return 'empty'
  if (label.length < LABEL_MIN) return 'too_short'
  if (label.length > LABEL_MAX) return 'too_long'
  if (!/^[a-z][a-z0-9-]*$/.test(label) || label.endsWith('-') || label.includes('--')) return 'invalid'
  if (RESERVED_LABELS.includes(label)) return 'reserved'
  return null
}

/** What the user typed: trimmed and lower case. Dots stay, so a pasted full address fails validation instead of being cut silently. */
export const normalizeLabel = (input: string): string => input.trim().toLowerCase()

export const fullAddress = (label: string, hostname: string): string => `${label}.${hostname}`

export type ExpiryPreset = '24h' | '7d' | '30d' | 'none'
export const EXPIRY_PRESETS: ExpiryPreset[] = ['24h', '7d', '30d', 'none']

/** The `expiresAt` for a preset (RFC 3339), or null for "no expiry" */
export function expiryFor(preset: ExpiryPreset, now: Date = new Date()): string | null {
  const hours = { '24h': 24, '7d': 24 * 7, '30d': 24 * 30, none: 0 }[preset]
  return hours === 0 ? null : new Date(now.getTime() + hours * 3_600_000).toISOString()
}

export interface Remaining { unit: 'days' | 'hours' | 'minutes' | 'expired'; n: number }

/** Time left until `expiresAt`, in the largest sensible unit (for the countdown badge) */
export function remaining(expiresAt: string, now: Date = new Date()): Remaining {
  const ms = new Date(expiresAt).getTime() - now.getTime()
  if (!(ms > 0)) return { unit: 'expired', n: 0 }
  const minutes = Math.ceil(ms / 60_000)
  if (minutes >= 48 * 60) return { unit: 'days', n: Math.floor(minutes / (24 * 60)) }
  if (minutes >= 60) return { unit: 'hours', n: Math.floor(minutes / 60) }
  return { unit: 'minutes', n: Math.max(1, minutes) }
}
