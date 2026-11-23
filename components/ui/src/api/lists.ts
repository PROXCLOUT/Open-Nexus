import { api, unwrap, query } from '@/composables/useApi'
import type { TableParams } from '@/composables/useTable'
import type { Backup, Page, Service, Subscription, S } from './types'

/**
 * The API has no global collections for services, backups and customer help requests (only per subscription).
 * These helpers fan out over the visible subscriptions and apply search, sort and paging on the client.
 * Listed as gap in the UI README; replace with global endpoints when they exist.
 */

let subsCache: { at: number; items: Subscription[] } | null = null

export async function allSubscriptions(force = false): Promise<Subscription[]> {
  if (!force && subsCache && Date.now() - subsCache.at < 10_000) return subsCache.items
  const items: Subscription[] = []
  for (let page = 1; page <= 20; page++) {
    const res = await unwrap(api.GET('/subscriptions', { params: { query: query({ page, perPage: 100, sort: 'name' }) } }))
    items.push(...res.items)
    if (items.length >= res.total) break
  }
  subsCache = { at: Date.now(), items }
  return items
}

export function invalidateSubscriptions() { subsCache = null }

/** Client-side search, sort and paging over an already loaded array. */
export function pageOf<T extends object>(rows: T[], p: TableParams, searchKeys: (keyof T)[]): Page<T> {
  let out = rows
  if (p.q) {
    const q = p.q.toLowerCase()
    out = out.filter((r) => searchKeys.some((k) => String(r[k] ?? '').toLowerCase().includes(q)))
  }
  if (p.sort) {
    const desc = p.sort.startsWith('-')
    const key = (desc ? p.sort.slice(1) : p.sort) as keyof T
    out = [...out].sort((a, b) => String(a[key] ?? '').localeCompare(String(b[key] ?? ''), undefined, { numeric: true }) * (desc ? -1 : 1))
  }
  const start = (p.page - 1) * p.perPage
  return { items: out.slice(start, start + p.perPage), total: out.length, page: p.page, perPage: p.perPage }
}

export type ServiceRow = Service & { subscriptionName: string; customerName?: string }

export async function allServices(): Promise<ServiceRow[]> {
  const subs = await allSubscriptions()
  const lists = await Promise.all(subs.map(async (s) => {
    const res = await unwrap(api.GET('/subscriptions/{subscriptionId}/services', { params: { path: { subscriptionId: s.id }, query: query({ perPage: 100 }) } }))
    return res.items.map((svc) => ({ ...svc, subscriptionName: s.name, customerName: s.customerName }))
  }))
  return lists.flat()
}

export type HelpRow = S['HelpRequest'] & { subscriptionName: string }

export async function allHelpRequests(): Promise<HelpRow[]> {
  const subs = await allSubscriptions()
  const lists = await Promise.all(subs.map(async (s) => {
    const res = await unwrap(api.GET('/subscriptions/{subscriptionId}/help-requests', { params: { path: { subscriptionId: s.id }, query: query({ perPage: 100 }) } }))
    return res.items.map((h) => ({ ...h, subscriptionName: s.name }))
  }))
  return lists.flat().sort((a, b) => b.createdAt.localeCompare(a.createdAt))
}

export async function backupsOf(subscriptionId: string, p: TableParams): Promise<Page<Backup>> {
  return unwrap(api.GET('/subscriptions/{subscriptionId}/backups', { params: { path: { subscriptionId }, query: query(p) } }))
}
