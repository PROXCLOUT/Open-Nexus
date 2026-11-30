import type { S } from '@/api/types'

export type PasswordLinkResult = S['PasswordLinkResult']
export type PasswordLinkMode = 'email' | 'link'

/** Choices of the lifetime in hours: 1 hour to 14 days, default 72 hours (contract `expiresInHours`). */
export const LIFETIMES = [1, 24, 72, 168, 336] as const
export const DEFAULT_LIFETIME = 72

/** Body fields of the two ways to hand a link over: by e-mail, or to copy (no mail needed). */
export function linkOptions(mode: PasswordLinkMode, hours: number | string): { sendEmail: boolean; returnLink: boolean; expiresInHours: number } {
  const h = Number(hours)
  return { sendEmail: mode === 'email', returnLink: mode === 'link', expiresInHours: Number.isFinite(h) && h >= 1 && h <= 336 ? Math.round(h) : DEFAULT_LIFETIME }
}

/** The token of a `#token=…` fragment (it never reaches a server); empty when absent. */
export function tokenFromHash(hash: string): string {
  const m = /^#?(?:.*&)?token=([A-Za-z0-9_-]{1,200})(?:&.*)?$/.exec(hash)
  return m ? m[1]! : ''
}
