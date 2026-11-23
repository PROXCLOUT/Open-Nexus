import { api, unwrap, query } from '@/composables/useApi'
import type { TableParams } from '@/composables/useTable'
import type { Backup, Page, Service, Subscription, S } from './types'

/**
 * Collections come from the global endpoints (`GET /services`, `/domains`, `/backups`, `/help-requests`, `/projects`).
 * Filters (customerId, subscriptionId, projectId, environmentId, kind, status, q, sort) are sent to the server.
 * The helpers here only load "all rows" (up to 500) for name lookups and small summaries.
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

/** Client-side search, sort and paging over an already loaded array (small local lists only). */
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

/** Scope filters shared by the global lists. */
export interface Scope { customerId?: string; subscriptionId?: string; projectId?: string; environmentId?: string }
const clean = (o: Record<string, unknown>) => Object.fromEntries(Object.entries(o).filter(([, v]) => v !== undefined && v !== ''))

export type ServiceRow = Service

export function listServices(p: Partial<TableParams> & Scope & { kind?: string; status?: string }): Promise<Page<Service>> {
  return unwrap(api.GET('/services', { params: { query: query(clean(p)) } }))
}

/** All visible services (for name lookups and summaries). */
export async function allServices(scope: Scope = {}): Promise<Service[]> {
  const items: Service[] = []
  for (let page = 1; page <= 5; page++) {
    const res = await listServices({ ...scope, page, perPage: 100, sort: 'name' })
    items.push(...res.items)
    if (items.length >= res.total) break
  }
  return items
}

export type HelpRow = S['HelpRequest']

export async function allHelpRequests(): Promise<HelpRow[]> {
  const res = await unwrap(api.GET('/help-requests', { params: { query: query({ perPage: 100, sort: '-createdAt' }) } }))
  return res.items
}

export function listBackups(p: Partial<TableParams> & Scope & { kind?: string }): Promise<Page<Backup>> {
  return unwrap(api.GET('/backups', { params: { query: query(clean(p)) } }))
}

export async function allBackups(scope: Scope = {}): Promise<Backup[]> {
  const res = await listBackups({ ...scope, perPage: 100, sort: '-createdAt' })
  return res.items
}
