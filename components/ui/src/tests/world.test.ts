import { describe, expect, it } from 'vitest'
import { INTERNET_ID, normalize, problemNodes, reuse, type RawWorld, type Topology } from '../composables/useTopology'
import { hierarchy, layoutTopology } from '../components/world/layout'
import { demoTopology } from '../views/world/demo'

const raw = {
  nodes: [
    { id: 'n1', name: 'atlas', status: 'online', roles: ['web', 'ai'], local: true, healthy: true, cells: 2, memoryTotalMB: 1000, memoryUsedMB: 250 },
    { id: 'n2', name: 'borealis', status: 'offline', roles: ['web'], local: false },
  ],
  subscriptions: [
    { id: 's1', name: 'Shop', nodeId: 'n1', status: 'active', customerName: 'Nord', limits: { memoryMB: 1000, maxServices: 5 }, usage: { services: 2, memoryMB: 100 } },
    { id: 's2', name: 'Blog', nodeId: 'n2', status: 'error', limits: {}, usage: {} },
    { id: 's3', name: 'Waise', nodeId: 'gone', status: 'active', limits: {}, usage: {} },
  ],
  services: [
    { id: 'v1', subscriptionId: 's1', name: 'web', kind: 'app', status: 'online' },
    { id: 'v2', subscriptionId: 's1', name: 'db', kind: 'database', status: 'error' },
    { id: 'v3', subscriptionId: 'unknown', name: 'lost', kind: 'app', status: 'online' },
  ],
  domains: [{ id: 'd1', hostname: 'shop.example', subscriptionId: 's1', serviceId: 'v1', certificate: 'pending', verification: { status: 'verified' }, dnsTarget: { type: 'A', value: '1.2.3.4' } }],
  backups: [{ id: 'b1', subscriptionId: 's1', label: 'x', kind: 'full', status: 'failed', createdAt: '2026-01-01T00:00:00Z' }],
  providers: null,
  webhooks: [{ id: 'w1', subscriptionId: null, url: 'https://hooks.example.org/x', events: ['a'], createdAt: '', lastDelivery: { ok: false, consecutiveFailures: 4 } }],
  automations: null,
} as unknown as RawWorld

describe('useTopology normalize', () => {
  const t = normalize(raw)
  const node = (id: string) => t.nodes.find((n) => n.id === id)

  it('builds the contract shape with unique ids and valid edges', () => {
    const ids = new Set(t.nodes.map((n) => n.id))
    expect(ids.size).toBe(t.nodes.length)
    for (const e of t.edges) { expect(ids.has(e.from)).toBe(true); expect(ids.has(e.to)).toBe(true) }
    expect(new Set(t.edges.map((e) => e.id)).size).toBe(t.edges.length)
    expect(node(INTERNET_ID)?.type).toBe('internet')
  })

  it('maps statuses', () => {
    expect(node('server:n1')?.status).toBe('ok')
    expect(node('server:n2')?.status).toBe('critical')
    expect(node('project:s2')?.status).toBe('critical')
    expect(node('service:v2')?.status).toBe('critical')
    expect(node('domain:d1')?.status).toBe('warning')
    expect(node('webhook:w1')?.status).toBe('critical')
    expect(node('backup:server:n1')?.status).toBe('critical')
  })

  it('links children to parents and drops orphans', () => {
    expect(node('project:s1')?.parentId).toBe('server:n1')
    expect(node('service:v1')?.parentId).toBe('project:s1')
    expect(node('domain:d1')?.parentId).toBe('service:v1')
    expect(node('service:v3')).toBeUndefined()
    expect(node('project:s3')?.parentId).toBeUndefined()
    expect(t.edges.some((e) => e.kind === 'contains' && e.from === 'server:n1' && e.to === 'project:s1')).toBe(true)
  })

  it('tolerates unavailable endpoints (null) and lists problems worst first', () => {
    expect(t.nodes.some((n) => n.type === 'ai' || n.type === 'automation')).toBe(false)
    const p = problemNodes(t)
    expect(p[0]!.status).toBe('critical')
    expect(p.at(-1)!.status).toBe('warning')
  })

  it('reuse keeps the previous object when nothing changed', () => {
    const again = normalize(raw)
    expect(reuse(t, again)).toBe(t)
    expect(reuse(t, { nodes: [], edges: [] })).not.toBe(t)
  })
})

describe('layout', () => {
  const finite = (t: Topology) => {
    const l = layoutTopology(t)
    for (const n of t.nodes) {
      const p = l.pos.get(n.id)
      expect(p, n.id).toBeDefined()
      expect(Number.isFinite(p!.x) && Number.isFinite(p!.y)).toBe(true)
    }
    for (const v of Object.values(l.bounds)) expect(Number.isFinite(v)).toBe(true)
    return l
  }

  it('handles empty and tiny graphs without NaN', () => {
    finite({ nodes: [], edges: [] })
    finite(normalize({ ...raw, nodes: [], subscriptions: [], services: [], domains: [], backups: [], webhooks: [] }))
    finite(normalize(raw))
  })

  it('is deterministic', () => {
    const a = layoutTopology(normalize(raw)), b = layoutTopology(normalize(raw))
    expect([...a.pos]).toEqual([...b.pos])
  })

  it('keeps existing positions stable when a leaf node is added elsewhere', () => {
    const base = demoTopology()
    const before = layoutTopology(base)
    const extra: Topology = { nodes: [...base.nodes, { id: 'webhook:new', type: 'webhook', label: 'zzz', status: 'ok', link: '/' }], edges: base.edges }
    const after = layoutTopology(extra)
    const core = base.nodes.filter((n) => n.type === 'server' || n.type === 'project' || n.type === 'service' || n.type === 'domain')
    for (const n of core) {
      const p = before.pos.get(n.id)!, q = after.pos.get(n.id)!
      expect(Math.hypot(p.x - q.x, p.y - q.y)).toBeLessThan(0.001)
    }
  })

  it('lays out ~150 demo nodes without overlaps of the core hierarchy', () => {
    const t = demoTopology()
    expect(t.nodes.length).toBeGreaterThan(140)
    const l = finite(t)
    const pts = t.nodes.map((n) => l.pos.get(n.id)!)
    let overlaps = 0
    for (let i = 0; i < pts.length; i++) for (let j = i + 1; j < pts.length; j++) {
      if (Math.hypot(pts[i]!.x - pts[j]!.x, pts[i]!.y - pts[j]!.y) < (pts[i]!.r + pts[j]!.r) * 0.8) overlaps++
    }
    expect(overlaps).toBe(0)
  })

  it('lays out ~300 demo nodes quickly', () => {
    const t = demoTopology(0, 2)
    expect(t.nodes.length).toBeGreaterThan(280)
    const t0 = performance.now()
    finite(t)
    expect(performance.now() - t0).toBeLessThan(500)
  })

  it('hierarchy lists parents before children and every node once', () => {
    const t = demoTopology()
    const h = hierarchy(t)
    expect(h.length).toBe(t.nodes.length)
    const seen = new Set<string>()
    for (const { node } of h) {
      if (node.parentId) expect(seen.has(node.parentId)).toBe(true)
      seen.add(node.id)
    }
  })
})
