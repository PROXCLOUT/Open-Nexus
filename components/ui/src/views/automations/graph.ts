import type { AutomationDefinition } from '@/api/types'
import type { StepType } from './steps'

export const NODE_W = 232
export const NODE_H = 68
const GAP_X = 56
const GAP_Y = 72

export type NodeKind = 'trigger' | StepType
export interface GNode { id: string; kind: NodeKind; /** index in `steps`, -1 for the trigger */ index: number; x: number; y: number; depth: number }
export interface GEdge { from: string; to: string; branch?: 'yes' | 'no'; /** step index after which a new step is inserted on this edge (-1 = after the trigger); undefined for branches */ insertAfter?: number }
export interface Graph { nodes: GNode[]; edges: GEdge[]; width: number; height: number }

/**
 * Auto layout, top to bottom: depth = longest forward path from the trigger, lane = column.
 * A condition continues on its "yes" path in the same lane; the "no" path moves one lane to the right.
 * Steps run in list order unless a condition jumps to `then` / `else`.
 */
export function buildGraph(def: Pick<AutomationDefinition, 'steps'>): Graph {
  const steps = def.steps
  const ids = ['trigger', ...steps.map((s) => s.id)]
  const indexOf = new Map(steps.map((s, i) => [s.id, i]))
  const edges: GEdge[] = []
  if (steps.length) edges.push({ from: 'trigger', to: steps[0].id, insertAfter: -1 })
  steps.forEach((s, i) => {
    const next = steps[i + 1]?.id
    if (s.type === 'condition') {
      const c = s.config as { then?: string; else?: string }
      const yes = c.then && indexOf.has(c.then) ? c.then : next
      const no = c.else && indexOf.has(c.else) ? c.else : next
      if (yes) edges.push({ from: s.id, to: yes, branch: 'yes' })
      if (no) edges.push({ from: s.id, to: no, branch: 'no' })
    } else if (next) edges.push({ from: s.id, to: next, insertAfter: i })
  })

  const depth = new Map<string, number>()
  const longest = new Map<string, number>([['trigger', 0]])
  for (const id of ids) {
    for (const e of edges.filter((x) => x.from === id)) {
      const forward = (indexOf.get(e.to) ?? 0) > (indexOf.get(id) ?? -1)
      if (forward) longest.set(e.to, Math.max(longest.get(e.to) ?? 0, (longest.get(id) ?? 0) + 1))
    }
  }
  // Unreachable steps (no incoming edge) sit one row below their predecessor in the list.
  ids.forEach((id, i) => { depth.set(id, longest.get(id) ?? (i === 0 ? 0 : (depth.get(ids[i - 1]) ?? 0) + 1)) })

  const lane = new Map<string, number>([['trigger', 0]])
  const taken = new Set<string>(['0:0'])
  const free = (d: number, l: number) => { while (taken.has(`${d}:${l}`)) l++; return l }
  for (const id of ids) {
    const base = lane.get(id) ?? 0
    for (const e of edges.filter((x) => x.from === id)) {
      if (lane.has(e.to)) continue
      const d = depth.get(e.to) ?? 0
      const l = free(d, e.branch === 'no' ? base + 1 : base)
      lane.set(e.to, l)
      taken.add(`${d}:${l}`)
    }
  }

  const nodes: GNode[] = ids.map((id, i) => ({
    id, kind: i === 0 ? 'trigger' : steps[i - 1].type, index: i - 1,
    depth: depth.get(id) ?? 0, x: (lane.get(id) ?? 0) * (NODE_W + GAP_X), y: (depth.get(id) ?? 0) * (NODE_H + GAP_Y),
  }))
  return { nodes, edges, width: Math.max(...nodes.map((n) => n.x)) + NODE_W, height: Math.max(...nodes.map((n) => n.y)) + NODE_H }
}

/** Cubic path from the bottom centre of `a` to the top centre of `b`. */
export function edgePath(a: GNode, b: GNode): string {
  const x1 = a.x + NODE_W / 2
  const y1 = a.y + NODE_H
  const x2 = b.x + NODE_W / 2
  const y2 = b.y
  const d = Math.max(36, Math.abs(y2 - y1) / 2)
  return `M ${x1} ${y1} C ${x1} ${y1 + d}, ${x2} ${y2 - d}, ${x2} ${y2}`
}

export function edgeMid(a: GNode, b: GNode): { x: number; y: number } {
  return { x: (a.x + b.x) / 2 + NODE_W / 2, y: (a.y + NODE_H + b.y) / 2 }
}
