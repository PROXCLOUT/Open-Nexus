import { computed, onMounted, onUnmounted, ref, shallowRef } from 'vue'
import { api, unwrap, query } from '@/composables/useApi'
import { allSubscriptions } from '@/api/lists'
import type { Backup, Domain, NexusNode, Service, Subscription, S } from '@/api/types'

type Automation = S['Automation']
export type TopoType = 'internet' | 'server' | 'project' | 'service' | 'database' | 'domain' | 'backup' | 'ai' | 'webhook' | 'automation'
export type TopoStatus = 'ok' | 'warning' | 'critical' | 'unknown'
export type EdgeKind = 'contains' | 'routes_to' | 'uses' | 'replicates_to' | 'sends_to' | 'triggers'
export type Layer = 'server' | 'project' | 'service' | 'domain' | 'extern'

export interface TopoNode {
  id: string
  type: TopoType
  label: string
  status: TopoStatus
  parentId?: string
  /** Raw facts; keys are translated as `world.metric.<key>` in the UI. */
  metrics?: Record<string, number | string | null>
  /** Route of the real page */
  link: string
}
export interface TopoEdge {
  id: string
  from: string
  to: string
  kind: EdgeKind
  status: TopoStatus
  /** 0..1 relative traffic; undefined = no flow shown */
  traffic?: number
}
export interface Topology { nodes: TopoNode[]; edges: TopoEdge[] }

export const LAYER_OF: Record<TopoType, Layer> = {
  server: 'server', project: 'project', service: 'service', database: 'service', automation: 'service',
  domain: 'domain', internet: 'extern', backup: 'extern', ai: 'extern', webhook: 'extern',
}

/** Everything the aggregation needs; `null` = endpoint not available (501/403). */
export interface RawWorld {
  nodes: NexusNode[]
  subscriptions: Subscription[]
  services: Service[]
  domains: Domain[]
  backups: Backup[]
  providers: S['AiProvider'][] | null
  webhooks: S['Webhook'][] | null
  automations: Automation[] | null
}

export const INTERNET_ID = 'internet'

function serverStatus(n: NexusNode): TopoStatus {
  if (n.status === 'offline') return 'critical'
  if (n.status === 'draining') return 'warning'
  if (n.status === 'joining') return 'unknown'
  return n.healthy === false ? 'warning' : 'ok'
}
function projectStatus(s: Subscription): TopoStatus {
  return ({ active: 'ok', provisioning: 'unknown', suspended: 'warning', error: 'critical', deleting: 'warning' } as const)[s.status] ?? 'unknown'
}
function serviceStatus(s: Service): TopoStatus {
  if (s.status === 'error') return 'critical'
  if (s.status === 'online') return s.pendingRedeploy ? 'warning' : 'ok'
  return 'unknown'
}
function domainStatus(d: Domain): TopoStatus {
  if (d.certificate === 'failed' || d.verification.status === 'failed') return 'critical'
  if (d.certificate === 'pending' || d.verification.status === 'pending') return 'warning'
  return 'ok'
}
function providerStatus(p: S['AiProvider']): TopoStatus {
  if (!p.enabled) return 'unknown'
  return ({ ok: 'ok', unreachable: 'critical', auth_failed: 'warning', unknown: 'unknown' } as const)[p.status] ?? 'unknown'
}
function webhookStatus(w: S['Webhook']): TopoStatus {
  const d = w.lastDelivery
  if (!d || d.ok === undefined) return 'unknown'
  if (d.ok) return 'ok'
  return (d.consecutiveFailures ?? 1) >= 3 ? 'critical' : 'warning'
}
function backupTargetStatus(list: Backup[]): TopoStatus {
  if (!list.length) return 'unknown'
  const latest = [...list].sort((a, b) => b.createdAt.localeCompare(a.createdAt))[0]!
  if (latest.status === 'failed') return 'critical'
  if (list.some((b) => b.restoreTestResult === 'failed')) return 'warning'
  return latest.status === 'ready' ? 'ok' : 'unknown'
}
function hostOf(url: string): string {
  try { return new URL(url).host } catch { return url }
}
const byLabel = <T,>(items: T[], f: (x: T) => string) => [...items].sort((a, b) => f(a).localeCompare(f(b)))

/** Pure: raw API data -> normalized graph. Deterministic order (by label) so the layout stays stable. */
export function normalize(raw: RawWorld): Topology {
  const nodes: TopoNode[] = []
  const edges: TopoEdge[] = []
  const ids = new Set<string>()
  const addNode = (n: TopoNode) => { if (!ids.has(n.id)) { ids.add(n.id); nodes.push(n) } }
  const addEdge = (from: string, to: string, kind: EdgeKind, status: TopoStatus = 'ok', traffic?: number) => {
    if (!ids.has(from) || !ids.has(to)) return
    edges.push({ id: `${kind}:${from}>${to}`, from, to, kind, status, traffic })
  }

  addNode({ id: INTERNET_ID, type: 'internet', label: 'Internet', status: 'ok', link: '/domains' })

  const servers = byLabel(raw.nodes, (n) => n.name)
  for (const n of servers) {
    const mem = n.memoryTotalMB ? Math.round(((n.memoryUsedMB ?? 0) / n.memoryTotalMB) * 100) : null
    addNode({
      id: `server:${n.id}`, type: 'server', label: n.name, status: serverStatus(n), link: '/system/nodes',
      metrics: { roles: n.roles.join(', '), cells: n.cells ?? 0, cpu: n.cpuCount ?? null, memoryPercent: mem, uptime: n.uptimeSeconds ?? null },
    })
  }
  // Public ingress per web server. The API exposes no request rates: a nominal flow marks "routed", it is not a measurement.
  for (const n of servers) {
    if (n.roles.includes('web') || n.roles.length === 0) {
      const st = serverStatus(n)
      addEdge(INTERNET_ID, `server:${n.id}`, 'routes_to', st, st === 'critical' ? undefined : 0.35)
    }
  }
  const serverOf = (nodeId: string) => (ids.has(`server:${nodeId}`) ? `server:${nodeId}` : undefined)

  const subs = byLabel(raw.subscriptions, (s) => s.name)
  for (const s of subs) {
    const parentId = serverOf(s.nodeId)
    addNode({
      id: `project:${s.id}`, type: 'project', label: s.name, status: projectStatus(s), parentId, link: `/subscriptions/${s.id}`,
      metrics: {
        customer: s.customerName ?? null, plan: s.planName ?? null,
        services: s.usage.services ?? 0, maxServices: s.limits.maxServices, domains: s.usage.domains ?? 0,
        memoryMB: s.usage.memoryMB ?? 0, limitMemoryMB: s.limits.memoryMB, diskGB: s.usage.diskGB ?? 0, limitDiskGB: s.limits.diskGB,
      },
    })
    if (parentId) addEdge(parentId, `project:${s.id}`, 'contains')
  }

  for (const sv of byLabel(raw.services, (x) => x.name)) {
    const type: TopoType = sv.kind === 'database' ? 'database' : 'service'
    const pid = `project:${sv.subscriptionId}`
    if (!ids.has(pid)) continue
    addNode({ id: `service:${sv.id}`, type, label: sv.name, status: serviceStatus(sv), parentId: pid, link: `/services/${sv.id}`, metrics: { kind: sv.kind, state: sv.status, url: sv.url ?? null } })
    addEdge(pid, `service:${sv.id}`, 'contains')
  }

  for (const d of byLabel(raw.domains, (x) => x.hostname)) {
    const sid = d.serviceId && ids.has(`service:${d.serviceId}`) ? `service:${d.serviceId}` : undefined
    const pid = `project:${d.subscriptionId}`
    const parentId = sid ?? (ids.has(pid) ? pid : undefined)
    if (!parentId) continue
    const status = domainStatus(d)
    addNode({ id: `domain:${d.id}`, type: 'domain', label: d.hostname, status, parentId, link: '/domains', metrics: { certificate: d.certificate, verification: d.verification.status, dns: `${d.dnsTarget.type} ${d.dnsTarget.value}` } })
    addEdge(parentId, `domain:${d.id}`, 'contains')
  }

  // Backup targets: one per server that holds backed-up projects (the API has no explicit target object).
  const bySub = new Map<string, Backup[]>()
  for (const b of raw.backups) bySub.set(b.subscriptionId, [...(bySub.get(b.subscriptionId) ?? []), b])
  const perServer = new Map<string, Backup[]>()
  for (const s of subs) {
    const sid = serverOf(s.nodeId)
    const list = bySub.get(s.id)
    if (sid && list?.length) perServer.set(sid, [...(perServer.get(sid) ?? []), ...list])
  }
  for (const [sid, list] of perServer) {
    const srv = nodes.find((n) => n.id === sid)!
    const tid = `backup:${sid}`
    const status = backupTargetStatus(list)
    addNode({ id: tid, type: 'backup', label: `${srv.label} (Backup)`, status, link: '/backups', metrics: { count: list.length, failed: list.filter((b) => b.status === 'failed').length, sizeBytes: list.reduce((a, b) => a + (b.sizeBytes ?? 0), 0) } })
    for (const s of subs) if (serverOf(s.nodeId) === sid && bySub.get(s.id)?.length) addEdge(`project:${s.id}`, tid, 'replicates_to', status)
  }

  const aiHosts = servers.filter((n) => n.roles.includes('ai'))
  for (const p of byLabel(raw.providers ?? [], (x) => x.name)) {
    const id = `ai:${p.id}`
    addNode({ id, type: 'ai', label: p.name, status: providerStatus(p), link: '/ai', metrics: { provider: p.type, location: p.location, models: p.modelCount ?? 0 } })
    const host = p.location === 'local' ? (aiHosts[0] ?? servers[0]) : undefined
    if (host) addEdge(`server:${host.id}`, id, 'uses', providerStatus(p))
  }

  for (const w of byLabel(raw.webhooks ?? [], (x) => x.url)) {
    const id = `webhook:${w.id}`
    const status = webhookStatus(w)
    addNode({ id, type: 'webhook', label: hostOf(w.url), status, link: '/automations', metrics: { events: w.events.length, failures: w.lastDelivery?.consecutiveFailures ?? 0, httpStatus: w.lastDelivery?.httpStatus ?? null } })
    const from = w.subscriptionId && ids.has(`project:${w.subscriptionId}`) ? `project:${w.subscriptionId}` : servers[0] ? `server:${servers[0].id}` : undefined
    if (from) addEdge(from, id, 'sends_to', status, status === 'ok' ? 0.35 : 0.15)
  }

  for (const a of byLabel(raw.automations ?? [], (x) => x.name)) {
    const id = `automation:${a.id}`
    const pid = a.subscriptionId ? `project:${a.subscriptionId}` : undefined
    const failed = a.lastRun?.status === 'failed'
    const parentId = pid && ids.has(pid) ? pid : undefined
    addNode({ id, type: 'automation', label: a.name, status: failed ? 'warning' : a.enabled ? 'ok' : 'unknown', parentId, link: `/automations/${a.id}`, metrics: { enabled: a.enabled ? 1 : 0, steps: a.steps.length, trigger: a.trigger.type } })
    if (parentId) addEdge(parentId, id, 'contains')
  }

  return { nodes, edges }
}

/** Highest severity first, for "cycle through problems". */
export function problemNodes(t: Topology): TopoNode[] {
  const rank: Record<TopoStatus, number> = { critical: 0, warning: 1, unknown: 2, ok: 3 }
  return t.nodes.filter((n) => n.status === 'critical' || n.status === 'warning').sort((a, b) => rank[a.status] - rank[b.status] || a.id.localeCompare(b.id))
}

async function optional<T>(p: Promise<{ data?: T; error?: unknown; response: Response }>): Promise<T | null> {
  try { return await unwrap(p) } catch { return null }
}

async function fetchPaged<T>(get: (page: number) => Promise<{ items: T[]; total: number }>): Promise<T[]> {
  const items: T[] = []
  for (let page = 1; page <= 20; page++) {
    const r = await get(page)
    items.push(...r.items)
    if (items.length >= r.total || !r.items.length) break
  }
  return items
}

/**
 * The ONE function to swap once `GET /system/topology` exists: return that endpoint's `Topology` here.
 * Today the graph is aggregated client-side from the existing collections.
 */
export async function loadTopology(): Promise<Topology> {
  const [nodes, subscriptions, domains, providers, webhooks, automations] = await Promise.all([
    fetchPaged((page) => unwrap(api.GET('/system/nodes', { params: { query: query({ page, perPage: 100 }) } }))),
    allSubscriptions(true),
    fetchPaged((page) => unwrap(api.GET('/domains', { params: { query: query({ page, perPage: 100 }) } }))).catch(() => [] as Domain[]),
    optional(api.GET('/system/ai/providers', { params: { query: query({ perPage: 100 }) } })),
    optional(api.GET('/system/webhooks', { params: { query: query({ perPage: 100 }) } })),
    optional(api.GET('/automations', { params: { query: query({ perPage: 100 }) } })),
  ])
  const perSub = await Promise.all(subscriptions.map(async (s) => {
    const [svc, bak] = await Promise.all([
      optional(api.GET('/subscriptions/{subscriptionId}/services', { params: { path: { subscriptionId: s.id }, query: query({ perPage: 100 }) } })),
      optional(api.GET('/subscriptions/{subscriptionId}/backups', { params: { path: { subscriptionId: s.id }, query: query({ perPage: 100 }) } })),
    ])
    return { services: svc?.items ?? [], backups: bak?.items ?? [] }
  }))
  return normalize({
    nodes, subscriptions, domains,
    services: perSub.flatMap((x) => x.services), backups: perSub.flatMap((x) => x.backups),
    providers: providers?.items ?? null, webhooks: webhooks?.items ?? null, automations: automations?.items ?? null,
  })
}

/** Keeps the previous object when nothing changed, so the view does not re-render or re-layout. */
export function reuse(prev: Topology, next: Topology): Topology {
  return JSON.stringify(prev) === JSON.stringify(next) ? prev : next
}

/** Reactive topology with a 15 s refresh. `source` can be swapped (demo data, later the endpoint). */
export function useTopology(source: () => Promise<Topology> = loadTopology, intervalMs = 15_000) {
  const topology = shallowRef<Topology>({ nodes: [], edges: [] })
  const loading = ref(true)
  const error = ref(false)
  const updatedAt = ref<Date | null>(null)
  let timer: ReturnType<typeof setInterval> | undefined
  let busy = false

  async function refresh() {
    if (busy) return
    busy = true
    try {
      topology.value = reuse(topology.value, await source())
      updatedAt.value = new Date()
      error.value = false
    } catch { error.value = true } finally { busy = false; loading.value = false }
  }
  onMounted(() => { void refresh(); timer = setInterval(refresh, intervalMs) })
  onUnmounted(() => clearInterval(timer))
  return { topology, loading, error, updatedAt, refresh, count: computed(() => topology.value.nodes.length) }
}
