import type { Filters, Kind, ThreatMap, ThreatOrigin } from './model'
import { KINDS, topoIdOf } from './model'

export interface OriginAgg {
  id: string
  country: string
  asn: number | null
  asnName: string | null
  lat: number
  lon: number
  /** Volume after filtering (sum of flow counts; without flows the origin's own totals) */
  volume: number
  blocked: number
  bans: number
  byKind: Record<Kind, number>
  topRules: { ruleId: string; count: number }[]
}
export interface FlowLine { originId: string; targetId: string; kind: Kind; count: number }

const zeroKinds = (): Record<Kind, number> => Object.fromEntries(KINDS.map((k) => [k, 0])) as Record<Kind, number>

/** Resolves a target (topology id) to the server that carries it, via the parent chain of the topology. */
export type ServerOf = (topoId: string) => string | undefined

function flowVisible(targetTopoId: string, kind: Kind, f: Pick<Filters, 'kinds' | 'serverId'>, serverOf: ServerOf): boolean {
  if (f.kinds.length && !f.kinds.includes(kind)) return false
  if (f.serverId && serverOf(targetTopoId) !== f.serverId) return false
  return true
}

/**
 * Aggregates origins (country / AS) from the flows after applying kind and server filters.
 * Bubble size = volume. Origins without any flow keep their own totals when no filter narrows them down.
 */
export function aggregateOrigins(map: Pick<ThreatMap, 'origins' | 'flows'>, f: Pick<Filters, 'kinds' | 'serverId'>, serverOf: ServerOf): OriginAgg[] {
  const per = new Map<string, OriginAgg>()
  const base = (o: ThreatOrigin): OriginAgg => ({
    id: o.id, country: o.country, asn: o.asn ?? null, asnName: o.asnName ?? null, lat: o.lat, lon: o.lon,
    volume: 0, blocked: 0, bans: 0, byKind: zeroKinds(), topRules: o.topRules ?? [],
  })
  const byId = new Map(map.origins.map((o) => [o.id, o]))
  for (const fl of map.flows) {
    const o = byId.get(fl.originId)
    if (!o || !flowVisible(topoIdOf(fl.targetType, fl.targetId), fl.kind, f, serverOf)) continue
    const a = per.get(o.id) ?? base(o)
    a.volume += fl.count
    a.byKind[fl.kind] += fl.count
    per.set(o.id, a)
  }
  const narrowed = f.serverId !== null || (f.kinds.length > 0 && f.kinds.length < KINDS.length)
  for (const o of map.origins) {
    const a = per.get(o.id)
    if (a) { a.blocked = Math.min(o.blocked, a.volume); a.bans = o.bans }
    else if (!narrowed) per.set(o.id, { ...base(o), volume: o.requests, blocked: o.blocked, bans: o.bans })
  }
  return [...per.values()].sort((a, b) => b.volume - a.volume)
}

/** Strongest origin -> target flows (one line per origin/target/kind), limited for rendering. */
export function flowLines(map: Pick<ThreatMap, 'flows'>, f: Pick<Filters, 'kinds' | 'serverId'>, serverOf: ServerOf, limit = 120): FlowLine[] {
  return map.flows
    .filter((fl) => fl.count > 0 && flowVisible(topoIdOf(fl.targetType, fl.targetId), fl.kind, f, serverOf))
    .map((fl) => ({ originId: fl.originId, targetId: topoIdOf(fl.targetType, fl.targetId), kind: fl.kind, count: fl.count }))
    .sort((a, b) => b.count - a.count)
    .slice(0, limit)
}

/** Bubble radius with sqrt scaling (area ~ volume). */
export function bubbleRadius(volume: number, max: number, minR = 3, maxR = 20): number {
  if (max <= 0 || volume <= 0) return minR
  return minR + (maxR - minR) * Math.sqrt(Math.min(1, volume / max))
}

/** Totals per target x kind for the security heatmap. Values: blocked, detected, bans, cves (critical+high), malware. */
export const HEAT_COLUMNS = ['blocked', 'detected', 'bans', 'cves', 'malware'] as const
export type HeatColumn = (typeof HEAT_COLUMNS)[number]
export function heatRows(map: Pick<ThreatMap, 'targets'>): { id: string; label: string; type: string; values: Record<HeatColumn, number> }[] {
  return map.targets.map((t) => ({
    id: topoIdOf(t.type, t.id), label: t.label, type: t.type,
    values: { blocked: t.blocked, detected: t.detected, bans: t.bans, cves: (t.cves?.critical ?? 0) + (t.cves?.high ?? 0), malware: t.malware ?? 0 },
  })).sort((a, b) => sum(b.values) - sum(a.values))
}
const sum = (v: Record<string, number>) => Object.values(v).reduce((a, b) => a + b, 0)

/** Top rules across all origins. */
export function topRules(origins: Pick<ThreatOrigin, 'topRules'>[], n = 8): { ruleId: string; count: number }[] {
  const m = new Map<string, number>()
  for (const o of origins) for (const r of o.topRules ?? []) m.set(r.ruleId, (m.get(r.ruleId) ?? 0) + r.count)
  return [...m].map(([ruleId, count]) => ({ ruleId, count })).sort((a, b) => b.count - a.count).slice(0, n)
}
