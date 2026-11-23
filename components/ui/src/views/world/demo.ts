import { INTERNET_ID, type EdgeKind, type TopoEdge, type TopoNode, type TopoStatus, type Topology } from '@/composables/useTopology'

/** DEV ONLY (?demo=1): synthetic topology of ~150 nodes to check density. Never used by default. */
function rng(seed: number) {
  let s = seed >>> 0
  return () => { s = (Math.imul(s, 1664525) + 1013904223) >>> 0; return s / 4294967296 }
}

/** `scale` 1 = ~150 nodes, 2 = ~300 nodes (?demo=2). */
export function demoTopology(tick = 0, scale = 1): Topology {
  const r = rng(42)
  const nodes: TopoNode[] = [{ id: INTERNET_ID, type: 'internet', label: 'Internet', status: 'ok', link: '/domains' }]
  const edges: TopoEdge[] = []
  const edge = (from: string, to: string, kind: EdgeKind, status: TopoStatus = 'ok', traffic?: number) => edges.push({ id: `${kind}:${from}>${to}`, from, to, kind, status, traffic })
  const pick = <T,>(a: T[]) => a[Math.floor(r() * a.length)]!
  const status = (p: number): TopoStatus => { const x = r(); return x < p / 3 ? 'critical' : x < p ? 'warning' : 'ok' }

  const servers = ['atlas', 'borealis', 'cygnus', 'draco'].slice(0, 2 + scale).map((n, i) => {
    const id = `server:${n}`
    const st: TopoStatus = i === 2 ? 'warning' : 'ok'
    nodes.push({ id, type: 'server', label: n, status: st, link: '/system/nodes', metrics: { roles: 'web, db', cells: 6, cpu: 16, memoryPercent: 40 + Math.floor(r() * 45) + (tick % 3), uptime: 86400 * (3 + i) } })
    return id
  })
  for (const sv of servers) edge(INTERNET_ID, sv, 'routes_to', 'ok', 0.3 + r() * 0.7)
  const customers = ['Nord', 'Süd', 'Elbe', 'Rhein', 'Alpen', 'Küste', 'Harz', 'Spree']
  for (let p = 0; p < 16 * scale; p++) {
    const pid = `project:p${p}`
    const parent = servers[p % servers.length]!
    nodes.push({
      id: pid, type: 'project', label: `${customers[p % customers.length]} ${['Shop', 'Blog', 'Portal'][p % 3]}${p >= 8 ? ` ${Math.floor(p / 8) + 1}` : ''}`, status: status(0.15), parentId: parent, link: `/subscriptions/p${p}`,
      metrics: { customer: customers[p % customers.length]!, plan: 'Developer', services: 4, maxServices: 20, domains: 2, memoryMB: 1000 + Math.floor(r() * 5000), limitMemoryMB: 8192, diskGB: Math.floor(r() * 80), limitDiskGB: 100 },
    })
    edge(parent, pid, 'contains')
    const sc = 3 + Math.floor(r() * 5)
    for (let s = 0; s < sc; s++) {
      const sid = `service:p${p}s${s}`
      const db = s === 0
      nodes.push({ id: sid, type: db ? 'database' : 'service', label: db ? `db-${p}` : `${['web', 'api', 'worker', 'cms', 'cache'][s % 5]}-${p}`, status: status(0.12), parentId: pid, link: `/services/p${p}s${s}`, metrics: { kind: db ? 'database' : 'app', state: 'online', url: null } })
      edge(pid, sid, 'contains')
      if (!db && r() < 0.5) {
        const did = `domain:p${p}s${s}`
        nodes.push({ id: did, type: 'domain', label: `${['www', 'app', 'shop'][s % 3]}.kunde${p}.example`, status: status(0.15), parentId: sid, link: '/domains', metrics: { certificate: 'active', verification: 'verified', dns: 'CNAME edge.example' } })
        edge(sid, did, 'contains')
      }
    }
    if (p % 2 === 0) edge(pid, 'backup:b0', 'replicates_to')
    else edge(pid, 'backup:b1', 'replicates_to')
  }
  for (const [i, n] of ['Offsite S3', 'Lokales NAS'].entries()) nodes.push({ id: `backup:b${i}`, type: 'backup', label: n, status: i === 1 ? 'warning' : 'ok', link: '/backups', metrics: { count: 24, failed: i, sizeBytes: 3e10 } })
  for (const [i, n] of ['Anthropic', 'Ollama lokal', 'OpenAI'].entries()) {
    nodes.push({ id: `ai:${i}`, type: 'ai', label: n, status: i === 2 ? 'critical' : 'ok', link: '/ai', metrics: { provider: n, location: i === 1 ? 'local' : 'external', models: 4 } })
    edge(servers[i % 3]!, `ai:${i}`, 'uses', i === 2 ? 'critical' : 'ok', 0.4)
  }
  for (let w = 0; w < 6; w++) {
    nodes.push({ id: `webhook:${w}`, type: 'webhook', label: `hooks${w}.example.org`, status: w === 3 ? 'warning' : 'ok', link: '/automations', metrics: { events: 3, failures: w === 3 ? 2 : 0, httpStatus: 200 } })
    edge(pick(nodes.filter((n) => n.type === 'project')).id, `webhook:${w}`, 'sends_to', w === 3 ? 'warning' : 'ok', r())
  }
  for (let a = 0; a < 8; a++) {
    const parent = `project:p${a}`
    nodes.push({ id: `automation:${a}`, type: 'automation', label: `Ablauf ${a + 1}`, status: 'ok', parentId: parent, link: `/automations/${a}`, metrics: { enabled: 1, steps: 3, trigger: 'event' } })
    edge(parent, `automation:${a}`, 'contains')
  }
  // Keep only edges whose ends exist (backup targets are added after their edges).
  const ids = new Set(nodes.map((n) => n.id))
  return { nodes, edges: edges.filter((e) => ids.has(e.from) && ids.has(e.to)) }
}
