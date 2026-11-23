import { LAYER_OF, type TopoNode, type TopoType, type Topology } from '@/composables/useTopology'

export interface Placed { x: number; y: number; r: number }
export interface Orbit { cx: number; cy: number; r: number; type: TopoType }
export interface Layout {
  pos: Map<string, Placed>
  orbits: Orbit[]
  /** Outer ring radius of the external layer (0 if none) */
  outer: number
  /** Content bounds incl. node radii */
  bounds: { minX: number; minY: number; maxX: number; maxY: number }
}

export const NODE_R: Record<TopoType, number> = {
  server: 32, project: 21, service: 13, database: 13, automation: 12, domain: 10, internet: 24, backup: 15, ai: 15, webhook: 14,
}
const MIN_RING: Record<TopoType, number> = {
  server: 105, project: 58, service: 36, database: 36, automation: 34, domain: 30, internet: 0, backup: 0, ai: 0, webhook: 0,
}
const GAP = 26
const EXTERN_ORDER: TopoType[] = ['internet', 'ai', 'webhook', 'backup', 'automation']

/** Small deterministic string hash (FNV-1a) in [0,1). */
export function hash01(s: string): number {
  let h = 2166136261
  for (let i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619) }
  return ((h >>> 0) % 100000) / 100000
}

interface Tree { node: TopoNode; kids: Tree[]; extent: number; ring: number }

function childrenIndex(t: Topology) {
  const kids = new Map<string, TopoNode[]>()
  for (const n of t.nodes) if (n.parentId) kids.set(n.parentId, [...(kids.get(n.parentId) ?? []), n])
  return kids
}

const isRoot = (n: TopoNode, ids: Set<string>) => LAYER_OF[n.type] !== 'extern' && (!n.parentId || !ids.has(n.parentId)) && n.type !== 'automation'
const isExtern = (n: TopoNode, ids: Set<string>) => LAYER_OF[n.type] === 'extern' || (n.type === 'automation' && (!n.parentId || !ids.has(n.parentId)))

function build(n: TopoNode, kids: Map<string, TopoNode[]>): Tree {
  const sub = (kids.get(n.id) ?? []).map((k) => build(k, kids))
  const r = NODE_R[n.type]
  if (!sub.length) return { node: n, kids: sub, extent: r, ring: 0 }
  const arc = sub.reduce((a, k) => a + 2 * k.extent + GAP, 0)
  const maxExt = Math.max(...sub.map((k) => k.extent))
  const ring = Math.max(MIN_RING[n.type], arc / (2 * Math.PI), maxExt + r + 14)
  return { node: n, kids: sub, extent: ring + maxExt, ring }
}

/** Deterministic orbital layout: servers are cores, children orbit their parent, external things sit on the outer ring. */
export function layoutTopology(t: Topology): Layout {
  const pos = new Map<string, Placed>()
  const orbits: Orbit[] = []
  const ids = new Set(t.nodes.map((n) => n.id))
  const kids = childrenIndex(t)

  const place = (tree: Tree, x: number, y: number) => {
    pos.set(tree.node.id, { x, y, r: NODE_R[tree.node.type] })
    if (!tree.kids.length) return
    orbits.push({ cx: x, cy: y, r: tree.ring, type: tree.node.type })
    const arc = tree.kids.reduce((a, k) => a + 2 * k.extent + GAP, 0)
    let a = hash01(tree.node.id) * Math.PI * 2
    for (const k of tree.kids) {
      const span = ((2 * k.extent + GAP) / arc) * Math.PI * 2
      const mid = a + span / 2
      place(k, x + Math.cos(mid) * tree.ring, y + Math.sin(mid) * tree.ring)
      a += span
    }
  }

  const roots = t.nodes.filter((n) => isRoot(n, ids)).map((n) => build(n, kids))
  if (roots.length === 1) place(roots[0]!, 0, 0)
  else if (roots.length > 1) {
    const arc = roots.reduce((a, k) => a + 2 * k.extent + 60, 0)
    const ring = Math.max(arc / (2 * Math.PI), Math.max(...roots.map((r) => r.extent)) + 40)
    let a = -Math.PI / 2
    for (const k of roots) {
      const span = ((2 * k.extent + 60) / arc) * Math.PI * 2
      place(k, Math.cos(a + span / 2) * ring, Math.sin(a + span / 2) * ring)
      a += span
    }
  }

  let core = 0
  for (const p of pos.values()) core = Math.max(core, Math.hypot(p.x, p.y) + p.r)
  const externs = t.nodes.filter((n) => isExtern(n, ids)).sort((a, b) => EXTERN_ORDER.indexOf(a.type) - EXTERN_ORDER.indexOf(b.type) || a.label.localeCompare(b.label))
  let outer = 0
  if (externs.length) {
    outer = Math.max(core + 100, (externs.length * 48) / (2 * Math.PI))
    externs.forEach((n, i) => {
      const a = -Math.PI / 2 + (i / externs.length) * Math.PI * 2
      pos.set(n.id, { x: Math.cos(a) * outer, y: Math.sin(a) * outer, r: NODE_R[n.type] })
    })
  }

  relax(pos, t.nodes)

  let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity
  for (const p of pos.values()) {
    minX = Math.min(minX, p.x - p.r); maxX = Math.max(maxX, p.x + p.r)
    minY = Math.min(minY, p.y - p.r); maxY = Math.max(maxY, p.y + p.r)
  }
  if (!isFinite(minX)) { minX = -100; minY = -100; maxX = 100; maxY = 100 }
  return { pos, orbits, outer, bounds: { minX, minY, maxX, maxY } }
}

/** A few deterministic passes pushing overlapping nodes apart (the tree layout already avoids most overlaps). */
function relax(pos: Map<string, Placed>, nodes: TopoNode[]) {
  const list = nodes.map((n) => pos.get(n.id)).filter((p): p is Placed => !!p)
  for (let it = 0; it < 6; it++) {
    let moved = false
    for (let i = 0; i < list.length; i++) {
      const a = list[i]!
      for (let j = i + 1; j < list.length; j++) {
        const b = list[j]!
        const dx = b.x - a.x, dy = b.y - a.y
        const min = a.r + b.r + 8
        if (Math.abs(dx) > min || Math.abs(dy) > min) continue
        const d = Math.hypot(dx, dy)
        if (d >= min) continue
        const ux = d > 0.001 ? dx / d : 1, uy = d > 0.001 ? dy / d : 0
        const push = (min - d) / 2
        a.x -= ux * push; a.y -= uy * push; b.x += ux * push; b.y += uy * push
        moved = true
      }
    }
    if (!moved) break
  }
}

/** Hierarchical depth-first order: roots (servers) with their subtrees, then external nodes. Used for Tab order and the table view. */
export function hierarchy(t: Topology): { node: TopoNode; depth: number }[] {
  const ids = new Set(t.nodes.map((n) => n.id))
  const kids = childrenIndex(t)
  const out: { node: TopoNode; depth: number }[] = []
  const walk = (n: TopoNode, depth: number) => {
    out.push({ node: n, depth })
    for (const k of kids.get(n.id) ?? []) walk(k, depth + 1)
  }
  for (const n of t.nodes) if (isRoot(n, ids)) walk(n, 0)
  const externs = t.nodes.filter((n) => isExtern(n, ids)).sort((a, b) => EXTERN_ORDER.indexOf(a.type) - EXTERN_ORDER.indexOf(b.type) || a.label.localeCompare(b.label))
  for (const n of externs) out.push({ node: n, depth: 0 })
  return out
}
