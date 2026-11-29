import { computed, inject, onBeforeUnmount, onMounted, provide, reactive, ref, shallowRef, watch, type InjectionKey } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, unwrap, query } from './useApi'
import type { S } from '@/api/types'
import { loadTopology, useTopology, type Topology } from './useTopology'
import { useWidget } from './useWorldData'
import { useLiveFeed } from './useLiveFeed'
import { demoModeAllowed } from '@/utils/demoMode'
import { demoTopology } from '@/views/world/demo'
import { aggregateOrigins, flowLines, type ServerOf } from '@/components/world/data/flows'
import {
  demoAnomalies, demoCapacity, demoHealth, demoThreatMap, demoTopoOf, demoVulns,
} from '@/components/world/data/demo'
import {
  KINDS, RANGES, VIEWS, topoIdOf,
  type CapacityRow, type Filters, type HealthData, type Kind, type Range, type Selection, type SecurityAnomaly, type SituationReport, type ThreatMap, type ViewId, type Vuln,
} from '@/components/world/data/model'

/** Badges per topology node (infrastructure view). */
export interface NodeBadges { waf: number; bans: number; cves: number; malware: number; certDays: number | null }

const rawId = (topoId: string) => topoId.replace(/^[a-z]+:/, '')
const isRange = (v: unknown): v is Range => RANGES.includes(v as Range)
const isView = (v: unknown): v is ViewId => VIEWS.includes(v as ViewId)

export function createWorld() {
  const route = useRoute()
  const router = useRouter()

  // ---- demo mode: development builds only (`?demo=1`; `?demo=2` = about 300 topology nodes). Production always shows the real API. ----
  const demoAllowed = demoModeAllowed()
  const demoScale = computed(() => (!demoAllowed ? 0 : route.query.demo === '2' ? 2 : route.query.demo === '1' ? 1 : 0))
  const demoOn = computed(() => demoScale.value > 0)
  function setDemo(on: boolean) { void router.replace({ query: { ...route.query, demo: on ? '1' : undefined } }) }

  // ---- view + filters + selection (shared across all views) ----
  const view = computed<ViewId>({
    get: () => (isView(route.query.view) ? route.query.view : 'lage'),
    set: (v) => { void router.replace({ query: { ...route.query, view: v === 'lage' ? undefined : v } }) },
  })
  const filters = reactive<Filters>({
    range: isRange(route.query.range) ? route.query.range : '24h',
    kinds: [], serverId: null, q: '',
  })
  const selection = ref<Selection>(null)
  const live = ref(true)
  /** Last AI situation report (shared: the top bar shows its first sentence) */
  const report = shallowRef<SituationReport>()

  // ---- topology ----
  let tick = 0
  const source = (): Promise<Topology> => (demoOn.value ? Promise.resolve(demoTopology(tick++, demoScale.value)) : loadTopology())
  const topo = useTopology(source)
  watch(demoOn, () => { void topo.refresh() })
  const topoById = computed(() => new Map(topo.topology.value.nodes.map((n) => [n.id, n])))
  const serverOf: ServerOf = (id) => {
    for (let c = topoById.value.get(id); c; c = c.parentId ? topoById.value.get(c.parentId) : undefined) if (c.type === 'server') return c.id
    return undefined
  }
  const demoTopo = computed(() => demoTopoOf(topo.topology.value))
  const topoSig = computed(() => demoTopo.value.targets.length + ':' + demoTopo.value.servers.map((s) => s.id).join(','))
  const servers = computed(() => topo.topology.value.nodes.filter((n) => n.type === 'server'))

  // ---- widgets ----
  const serverParam = () => (filters.serverId ? rawId(filters.serverId) : undefined)
  const threat = useWidget<ThreatMap>({
    demoOn, everyMs: 30_000,
    deps: () => [filters.range, filters.serverId, filters.kinds.join(','), topoSig.value],
    real: () => unwrap(api.GET('/security/threat-map', { params: { query: query({ range: filters.range, nodeId: serverParam(), kinds: filters.kinds.length ? filters.kinds.join(',') : undefined }) } })),
    demo: () => demoThreatMap(demoTopo.value, filters.range),
  })
  const anomalies = useWidget<SecurityAnomaly[]>({
    demoOn, everyMs: 60_000, deps: () => [filters.range, topoSig.value, threat.source.value],
    real: async () => (await unwrap(api.GET('/security/anomalies', { params: { query: query({ range: filters.range, perPage: 50, sort: '-severity' }) } }))).items,
    demo: () => (threat.data.value ? demoAnomalies(demoTopo.value, threat.data.value) : []),
  })
  const capacity = useWidget<CapacityRow[]>({
    demoOn, everyMs: 60_000, deps: () => servers.value.map((s) => s.id).join(','),
    real: async () => {
      const list = servers.value
      if (!list.length) throw new Error('no nodes')
      const res = await Promise.allSettled(list.map(async (s) => ({ nodeId: rawId(s.id), name: s.label, capacity: await unwrap(api.GET('/system/nodes/{nodeId}/capacity', { params: { path: { nodeId: rawId(s.id) } } })) })))
      const ok = res.filter((r): r is PromiseFulfilledResult<CapacityRow> => r.status === 'fulfilled').map((r) => r.value)
      if (!ok.length) throw (res[0] as PromiseRejectedResult).reason
      return ok
    },
    demo: () => demoCapacity(demoTopo.value),
  })
  const vulns = useWidget<Vuln[]>({
    demoOn, everyMs: 120_000, deps: () => 'v',
    real: async () => (await unwrap(api.GET('/vulnerabilities', { params: { query: query({ perPage: 30, status: 'open' }) } }))).items,
    demo: () => demoVulns(),
  })
  const health = useWidget<HealthData>({
    demoOn, everyMs: 60_000, deps: () => servers.value.length,
    real: async () => {
      const [m, c, b] = await Promise.allSettled([
        unwrap(api.GET('/monitors', { params: { query: query({ perPage: 50 }) } })),
        unwrap(api.GET('/certificates', { params: { query: query({ perPage: 100 }) } })),
        unwrap(api.GET('/backups', { params: { query: query({ perPage: 50, sort: '-createdAt' }) } })),
      ])
      if (m.status === 'rejected' && c.status === 'rejected' && b.status === 'rejected') throw m.reason
      return {
        monitors: m.status === 'fulfilled' ? m.value.items.map((x) => ({ id: x.id, name: x.name, status: x.status === 'degraded' || x.status === 'down' || x.status === 'up' || x.status === 'paused' ? x.status : 'unknown', uptime24h: x.uptime24h ?? null, lastCheckAt: x.lastCheckAt ?? null })) : [],
        certs: c.status === 'fulfilled' ? c.value.items.map((x) => ({ id: x.id, host: x.hostname, notAfter: x.notAfter ?? null, status: x.status })) : [],
        backups: b.status === 'fulfilled' ? b.value.items.map((x) => ({ id: x.id, label: x.label, status: x.status, createdAt: x.createdAt, restoreTestResult: x.restoreTestResult ?? null, restoreTestedAt: x.restoreTestedAt ?? null })) : [],
        nodes: servers.value.map((s) => ({ id: s.id, name: s.label, status: s.status === 'critical' ? 'offline' : 'online', healthy: s.status === 'ok', uptimeSeconds: typeof s.metrics?.uptime === 'number' ? s.metrics.uptime : null })),
      }
    },
    demo: () => demoHealth(demoTopo.value),
  })

  // ---- derived: filtered origins/flows, badges, sentence ----
  const map = computed(() => threat.data.value)
  const origins = computed(() => (map.value ? aggregateOrigins(map.value, filters, serverOf) : []))
  const lines = computed(() => (map.value ? flowLines(map.value, filters, serverOf) : []))
  const badges = computed(() => {
    const out = new Map<string, NodeBadges>()
    const add = (id: string, f: Partial<NodeBadges>) => {
      const b = out.get(id) ?? { waf: 0, bans: 0, cves: 0, malware: 0, certDays: null }
      b.waf += f.waf ?? 0; b.bans += f.bans ?? 0; b.cves += f.cves ?? 0; b.malware += f.malware ?? 0
      out.set(id, b)
    }
    for (const t of map.value?.targets ?? []) {
      const id = topoIdOf(t.type, t.id)
      const f = { waf: t.blocked + t.detected, bans: t.bans, cves: (t.cves?.critical ?? 0) + (t.cves?.high ?? 0), malware: t.malware ?? 0 }
      add(id, f)
      const sv = serverOf(id)
      if (sv && sv !== id) add(sv, f)
    }
    const labelToId = new Map(topo.topology.value.nodes.filter((n) => n.type === 'domain').map((n) => [n.label, n.id]))
    for (const c of health.data.value?.certs ?? []) {
      const id = labelToId.get(c.host)
      if (!id || !c.notAfter) continue
      const days = Math.floor((Date.parse(c.notAfter) - Date.now()) / 86_400_000)
      const b = out.get(id) ?? { waf: 0, bans: 0, cves: 0, malware: 0, certDays: null }
      b.certDays = days
      out.set(id, b)
    }
    return out
  })

  const feed = useLiveFeed({ demoOn, topo: () => demoTopo.value, origins: () => map.value?.origins ?? [] })

  // ---- selection helpers ----
  function select(sel: Selection) { selection.value = sel }
  function clearSelection() { selection.value = null }
  /** Highlight id in the topology (server or target) for the current selection. */
  const focusTopoId = computed(() => (selection.value && (selection.value.type === 'server' || selection.value.type === 'target') ? selection.value.id : null))
  const selectedOrigin = computed(() => (selection.value?.type === 'origin' ? map.value?.origins.find((o) => o.id === selection.value!.id) ?? null : null))
  /** Server that carries the selected target (for map highlighting of flows). */
  const selectedServer = computed(() => (focusTopoId.value ? serverOf(focusTopoId.value) ?? focusTopoId.value : null))

  /** Evidence chips / anomaly markers / feed rows point at origins and targets; unknown references do nothing (returns false). */
  function focusRef(ref_: string): boolean {
    const [kind, ...rest] = ref_.includes(':') ? ref_.split(':') : ['', ref_]
    const id = rest.join(':')
    const m = map.value
    if (m?.origins.some((o) => o.id === (kind === 'origin' ? id : ref_))) { select({ type: 'origin', id: kind === 'origin' ? id : ref_ }); return true }
    const tid = kind === 'target' ? id : ref_
    if (topoById.value.has(tid)) { select({ type: tid.startsWith('server:') ? 'server' : 'target', id: tid }); return true }
    return false
  }
  function focusTarget(type: string, id: string): boolean { return focusRef(`target:${topoIdOf(type, id)}`) || focusRef(id) }

  // ---- sentence ----
  const totals = computed(() => map.value?.totals)

  // ---- time/keys ----
  onMounted(() => feed.start())
  watch(() => filters.range, (r) => { void router.replace({ query: { ...route.query, range: r === '24h' ? undefined : r } }) })
  // Demo toggle while running: reconnect the feed so demo events start/stop
  watch(demoOn, () => feed.start())
  onBeforeUnmount(() => feed.stop())

  return {
    route, router, demoAllowed, demoOn, demoScale, setDemo, view, filters, selection, live, report, topo, topoById, serverOf, servers, demoTopo,
    threat, anomalies, capacity, vulns, health, map, origins, lines, badges, feed, totals,
    select, clearSelection, focusTopoId, selectedOrigin, selectedServer, focusRef, focusTarget, KINDS: KINDS as Kind[],
  }
}

export type World = ReturnType<typeof createWorld>
const KEY: InjectionKey<World> = Symbol('world')
export function provideWorld(): World { const w = createWorld(); provide(KEY, w); return w }
export function useWorld(): World {
  const w = inject(KEY)
  if (!w) throw new Error('useWorld outside of the command center')
  return w
}
export type { S }
