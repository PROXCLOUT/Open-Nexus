import type { S } from '@/api/types'

/** Helpers of the WordPress toolkit views: states of a site, counts, the choice between cards and a table, waiting for a job. */
export type WpInstall = S['WordpressInstall']
export type WpComponent = S['WordpressComponent']

/** Up to this number of sites the page shows cards (one glance per site); beyond it a table keeps the page readable. */
export const CARD_LIMIT = 6
export const asCards = (count: number): boolean => count <= CARD_LIMIT

export const updateCount = (i: WpInstall): number => (i.updatesAvailable?.core ? 1 : 0) + (i.updatesAvailable?.plugins ?? 0) + (i.updatesAvailable?.themes ?? 0)
export const vulnerabilityCount = (i: WpInstall): number => {
  const c = i.vulnerabilityCounts
  return c ? (c.critical ?? 0) + (c.high ?? 0) + (c.medium ?? 0) + (c.low ?? 0) : 0
}

/** danger: a serious known vulnerability; warn: updates or smaller vulnerabilities; ok: nothing to do */
export function siteTone(i: WpInstall): 'ok' | 'warn' | 'danger' {
  const c = i.vulnerabilityCounts
  if (c && ((c.critical ?? 0) > 0 || (c.high ?? 0) > 0)) return 'danger'
  return updateCount(i) > 0 || vulnerabilityCount(i) > 0 ? 'warn' : 'ok'
}

export const hardeningCounts = (i: WpInstall): { ok: number; open: number } => {
  const fixable = (i.hardening ?? []).filter((h) => h.fixable)
  return { ok: fixable.filter((h) => h.status === 'ok').length, open: fixable.filter((h) => h.status !== 'ok').length }
}

/** Components with an update, plugins first (what people look for), then themes */
export const withUpdates = (i: WpInstall): { type: 'plugin' | 'theme'; c: WpComponent }[] => [
  ...(i.plugins ?? []).filter((c) => c.updateVersion).map((c) => ({ type: 'plugin' as const, c })),
  ...(i.themes ?? []).filter((c) => c.updateVersion).map((c) => ({ type: 'theme' as const, c })),
]

export const siteName = (i: WpInstall): string => {
  try { return new URL(i.siteUrl).host } catch { return i.siteUrl || i.path }
}

/** Sites with the most urgent state first, then by name */
export const sortSites = (items: WpInstall[]): WpInstall[] => {
  const rank = { danger: 0, warn: 1, ok: 2 } as const
  return [...items].sort((a, b) => rank[siteTone(a)] - rank[siteTone(b)] || siteName(a).localeCompare(siteName(b)))
}

export const TABS = ['overview', 'plugins', 'themes', 'security', 'updates', 'log'] as const
export type Tab = (typeof TABS)[number]
export const isTab = (v: unknown): v is Tab => typeof v === 'string' && (TABS as readonly string[]).includes(v)

/** Waits until a job has ended (the toolkit's quick actions finish within seconds). Resolves with the last state seen. */
export async function waitForJob<T extends { status: string }>(read: () => Promise<T>, tries = 90, every = 1000): Promise<T> {
  let last = await read()
  for (let n = 0; n < tries && last.status !== 'succeeded' && last.status !== 'failed'; n++) {
    await new Promise((r) => setTimeout(r, every))
    last = await read()
  }
  return last
}
