import { project } from '../geo/projection'
import type { FlowLine, OriginAgg } from './flows'
import type { Kind } from './model'

/** Reference point for servers: the API has no node coordinates, so servers sit in a small ring around it. */
export const HOME = { lat: 50.11, lon: 8.68 }

/** Map positions of the servers (stable per index): one server in the center, several on a ring of about 2 degrees. */
export function serverPositions(ids: string[]): Map<string, [number, number]> {
  const out = new Map<string, [number, number]>()
  ids.forEach((id, i) => {
    if (ids.length === 1) { out.set(id, project(HOME.lon, HOME.lat)); return }
    const a = (i / ids.length) * Math.PI * 2 - Math.PI / 2
    out.set(id, project(HOME.lon + Math.cos(a) * 3.2, HOME.lat + Math.sin(a) * 2.2))
  })
  return out
}

export interface GeoLine { key: string; originId: string; serverId: string; kind: Kind; count: number; x1: number; y1: number; cx: number; cy: number; x2: number; y2: number }

/** Origin -> server curves (merged per origin/server/kind). The control point lifts the arc toward the north. */
export function geoLines(lines: FlowLine[], origins: Map<string, OriginAgg>, serverOf: (topoId: string) => string | undefined, servers: Map<string, [number, number]>): GeoLine[] {
  const merged = new Map<string, GeoLine>()
  for (const l of lines) {
    const o = origins.get(l.originId)
    if (!o) continue
    const sid = serverOf(l.targetId) ?? [...servers.keys()][0]
    const to = sid ? servers.get(sid) : undefined
    if (!to || !sid) continue
    const key = `${l.originId}>${sid}:${l.kind}`
    const m = merged.get(key)
    if (m) { m.count += l.count; continue }
    const [x1, y1] = project(o.lon, o.lat)
    const [x2, y2] = to
    const dist = Math.hypot(x2 - x1, y2 - y1)
    merged.set(key, { key, originId: l.originId, serverId: sid, kind: l.kind, count: l.count, x1, y1, x2, y2, cx: (x1 + x2) / 2, cy: (y1 + y2) / 2 - dist * 0.22 })
  }
  return [...merged.values()].sort((a, b) => b.count - a.count)
}

export const curve = (g: Pick<GeoLine, 'x1' | 'y1' | 'cx' | 'cy' | 'x2' | 'y2'>) => `M${g.x1.toFixed(1)} ${g.y1.toFixed(1)}Q${g.cx.toFixed(1)} ${g.cy.toFixed(1)} ${g.x2.toFixed(1)} ${g.y2.toFixed(1)}`
export const bezier = (g: Pick<GeoLine, 'x1' | 'y1' | 'cx' | 'cy' | 'x2' | 'y2'>, u: number): [number, number] => {
  const v = 1 - u
  return [v * v * g.x1 + 2 * v * u * g.cx + u * u * g.x2, v * v * g.y1 + 2 * v * u * g.cy + u * u * g.y2]
}
