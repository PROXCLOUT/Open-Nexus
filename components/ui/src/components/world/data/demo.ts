/**
 * Synthetic data for the command center (`?demo=1`, always labelled "Demo-Daten"). Deterministic per seed so screenshots
 * and tests are stable; shaped exactly like the contract responses so real data can replace it per widget.
 */
import type { S } from '@/api/types'
import { COUNTRY_CODES, centroid } from '../geo/countries'
import type { CapacityRow, DemoTopo, HealthData, IpDetail, Kind, LiveEvent, OriginDetail, Range, SecurityAnomaly, SituationReport, ThreatMap, ThreatOrigin, Vuln } from './model'
import { KINDS, topoIdOf } from './model'
import type { TopoNode, Topology } from '@/composables/useTopology'

export function rng(seed: number) {
  let s = seed >>> 0
  return () => { s = (Math.imul(s, 1664525) + 1013904223) >>> 0; return s / 4294967296 }
}

/** Servers and targets (servers, domains, app services) from the topology; synthetic ones when it is empty. */
export function demoTopoOf(t: Topology | undefined): DemoTopo {
  const servers = (t?.nodes ?? []).filter((n) => n.type === 'server')
  if (!servers.length) {
    const names = ['atlas', 'borealis', 'cygnus']
    return {
      servers: names.map((n) => ({ id: `server:${n}`, label: n })),
      targets: names.flatMap((n, i) => [
        { type: 'node' as const, id: n, label: n, serverId: `server:${n}` },
        { type: 'domain' as const, id: `d${i}a`, label: `shop${i}.example`, serverId: `server:${n}` },
        { type: 'domain' as const, id: `d${i}b`, label: `blog${i}.example`, serverId: `server:${n}` },
      ]),
    }
  }
  const byId = new Map((t?.nodes ?? []).map((n) => [n.id, n]))
  const serverOf = (n: TopoNode): string | undefined => { for (let c: TopoNode | undefined = n; c; c = c.parentId ? byId.get(c.parentId) : undefined) if (c.type === 'server') return c.id; return undefined }
  const targets: DemoTopo['targets'] = []
  for (const s of servers) targets.push({ type: 'node', id: s.id.replace(/^server:/, ''), label: s.label, serverId: s.id })
  const doms = (t?.nodes ?? []).filter((n) => n.type === 'domain').slice(0, 14)
  for (const d of doms) { const sv = serverOf(d); if (sv) targets.push({ type: 'domain', id: d.id.replace(/^domain:/, ''), label: d.label, serverId: sv }) }
  return { servers: servers.map((s) => ({ id: s.id, label: s.label })), targets }
}

const RANGE_MUL: Record<Range, number> = { '1h': 0.045, '24h': 1, '7d': 6.2, '30d': 24 }
const HEAVY = ['CN', 'RU', 'US', 'BR', 'IN', 'VN', 'ID', 'UA', 'NL', 'DE', 'KR', 'TR', 'IR', 'PK']
const ASN_NAMES = ['Telecom', 'Hosting', 'Cloud', 'Mobile', 'Broadband', 'Datacenter', 'Networks', 'Backbone']
const RULES = ['942100', '941100', '930100', '920350', '913100', '932160', '933150', '949110', '920420', '944130']

/** ~`count` origins (country x AS) with volumes, ASN locations jittered around the country centroid. */
export function demoThreatMap(topo: DemoTopo, range: Range = '24h', count = 280, seed = 7): ThreatMap {
  const r = rng(seed)
  const mul = RANGE_MUL[range]
  const origins: ThreatOrigin[] = []
  for (let i = 0; i < count; i++) {
    const heavy = i < 70
    const cc = heavy ? HEAVY[i % HEAVY.length]! : COUNTRY_CODES[Math.floor(r() * COUNTRY_CODES.length)]!
    const c = centroid(cc)!
    const asn = 1000 + Math.floor(r() * 60000)
    const weight = (heavy ? 1 : 0.15) * Math.pow(r(), 2.2) * (1 + (HEAVY.indexOf(cc) >= 0 ? 1.5 : 0))
    const requests = Math.round((40 + weight * 9000) * mul)
    const blocked = Math.round(requests * (0.55 + r() * 0.4))
    origins.push({
      id: `${cc}-AS${asn}`, country: cc, asn, asnName: `${cc} ${ASN_NAMES[Math.floor(r() * ASN_NAMES.length)]}`,
      lat: Math.max(-70, Math.min(78, c.lat + (r() - 0.5) * 7)), lon: c.lon + (r() - 0.5) * 9, requests, blocked, bans: Math.round(blocked * r() * 0.02),
      topRules: [0, 1, 2].map((k) => ({ ruleId: RULES[Math.floor(r() * RULES.length)]!, count: Math.max(1, Math.round(blocked * (0.5 / (k + 1)) * r())) })),
    })
  }
  const targets: S['ThreatTarget'][] = topo.targets.map((t) => {
    const hot = t.type === 'node' ? 6 : 1
    const blocked = Math.round((200 + r() * 5000 * hot) * mul)
    return { type: t.type, id: t.id, label: t.label, blocked, detected: Math.round(blocked * (0.2 + r() * 0.5)), bans: Math.round(blocked * 0.01 * r() * 3), cves: { critical: r() < 0.25 ? 1 + Math.floor(r() * 3) : 0, high: Math.floor(r() * 5) }, malware: r() < 0.12 ? 1 + Math.floor(r() * 2) : 0 }
  })
  const flows: S['ThreatFlow'][] = []
  for (const o of origins) {
    const n = 1 + Math.floor(r() * 3)
    for (let k = 0; k < n; k++) {
      const t = topo.targets[Math.floor(r() * topo.targets.length)]!
      const kind = KINDS[Math.floor(Math.pow(r(), 1.6) * KINDS.length)]!
      flows.push({ originId: o.id, targetType: t.type, targetId: t.id, kind, count: Math.max(1, Math.round((o.requests / (n + 0.5)) * (0.4 + r()))) })
    }
  }
  const sum = (f: (o: ThreatOrigin) => number) => origins.reduce((a, o) => a + f(o), 0)
  const buckets = 24
  const now = Date.now()
  const stepMs = ({ '1h': 3_600_000, '24h': 86_400_000, '7d': 604_800_000, '30d': 2_592_000_000 }[range]) / buckets
  const total = sum((o) => o.blocked)
  const timeline = Array.from({ length: buckets }, (_, i) => {
    const wave = 0.6 + 0.4 * Math.sin((i / buckets) * Math.PI * 2 + 1) + (i === buckets - 4 ? 1.4 : 0)
    const blocked = Math.round((total / buckets) * wave * (0.8 + r() * 0.4))
    return { t: new Date(now - (buckets - i) * stepMs).toISOString(), blocked, detected: Math.round(blocked * 0.35), bans: Math.round(blocked * 0.012) }
  })
  return {
    generatedAt: new Date(now).toISOString(), range, geoip: 'ok',
    totals: { blocked: total, detected: Math.round(total * 0.38), bans: sum((o) => o.bans), loginFailures: Math.round(total * 0.07), malwareFindings: targets.reduce((a, t) => a + (t.malware ?? 0), 0), criticalCves: targets.reduce((a, t) => a + (t.cves?.critical ?? 0), 0) },
    origins, targets, flows, timeline,
    recent: Array.from({ length: 12 }, (_, i) => demoEvent(topo, origins, r, now - i * 4000)),
    attribution: 'IP-Geolokalisierung: DB-IP Lite (CC BY 4.0), Karte: Natural Earth',
  }
}

const EVENT_TYPES: LiveEvent['type'][] = ['waf.blocked', 'waf.blocked', 'waf.blocked', 'waf.detected', 'ips.banned', 'login.failed_burst', 'login.failed_burst', 'ips.unbanned', 'malware.found', 'vulnerability.new_critical', 'cert.expiring']

export function demoEvent(topo: DemoTopo, origins: ThreatOrigin[], r: () => number, at = Date.now()): LiveEvent {
  const type = EVENT_TYPES[Math.floor(r() * EVENT_TYPES.length)]!
  const o = origins[Math.floor(Math.pow(r(), 2) * origins.length)]!
  const t = topo.targets[Math.floor(r() * topo.targets.length)]!
  const crit = type === 'malware.found' || type === 'vulnerability.new_critical'
  return {
    type, time: new Date(at).toISOString(),
    severity: crit ? 'critical' : type === 'waf.blocked' || type === 'ips.banned' || type === 'login.failed_burst' ? (r() < 0.25 ? 'warning' : 'info') : 'warning',
    target: { type: t.type, id: t.id, label: t.label },
    origin: type === 'cert.expiring' || type === 'vulnerability.new_critical' ? null : { country: o.country, asn: o.asn ?? null },
    ruleId: type.startsWith('waf') ? RULES[Math.floor(r() * RULES.length)]! : null,
    messageKey: `cc.event.${type}`,
    params: type === 'cert.expiring' ? { days: 3 + Math.floor(r() * 9) } : type === 'vulnerability.new_critical' ? { cve: `CVE-2026-${1000 + Math.floor(r() * 8000)}` } : {},
    link: t.type === 'domain' ? '/domains' : '/system/nodes',
  }
}

export function demoOriginDetail(o: ThreatOrigin, topo: DemoTopo, range: Range): OriginDetail {
  const r = rng(o.id.length * 31 + o.requests)
  const now = Date.now()
  return {
    origin: o,
    asns: [{ asn: o.asn ?? 0, name: o.asnName ?? '', requests: o.requests, blocked: o.blocked }, { asn: 64500 + Math.floor(r() * 400), name: `${o.country} Transit`, requests: Math.round(o.requests * 0.3), blocked: Math.round(o.blocked * 0.2) }],
    targets: topo.targets.slice(0, 4).map((t) => ({ type: t.type, id: t.id, label: t.label, blocked: Math.round(o.blocked * r() * 0.5), detected: Math.round(o.blocked * r() * 0.2), bans: Math.round(r() * 3) })),
    timeline: Array.from({ length: 24 }, (_, i) => ({ t: new Date(now - (24 - i) * (range === '1h' ? 150_000 : 3_600_000)).toISOString(), blocked: Math.round((o.blocked / 24) * (0.3 + r() * 1.4)), bans: r() < 0.1 ? 1 : 0 })),
    topIps: Array.from({ length: 5 }, (_, i) => ({ ip: `${100 + Math.floor(r() * 100)}.${Math.floor(r() * 255)}.${Math.floor(r() * 255)}.0/24`, masked: true, count: Math.round(o.blocked * (0.4 / (i + 1))), banned: i < 2 })),
  }
}

export function demoIp(ip: string): IpDetail {
  const now = Date.now()
  return {
    ip, country: 'CN', asn: 4134, asnName: 'Demo Telecom', firstSeenAt: new Date(now - 6 * 86_400_000).toISOString(), lastSeenAt: new Date(now - 90_000).toISOString(),
    wafHits: [], bans: [], loginFailures: 41, classification: 'scanner', allowlisted: false,
    actions: [{ id: 'ban', operationId: 'createIpsDecision', available: true }, { id: 'unban', operationId: 'deleteIpsDecision', available: false }, { id: 'allowlist', operationId: 'updateSystemIps', available: true }],
  }
}

export function demoAnomalies(topo: DemoTopo, map: ThreatMap): SecurityAnomaly[] {
  const server = topo.targets.find((t) => t.type === 'node') ?? topo.targets[0]!
  const dom = topo.targets.find((t) => t.type === 'domain') ?? server
  const org = [...map.origins].sort((a, b) => b.requests - a.requests)[3] ?? map.origins[0]!
  const now = Date.now()
  return [
    { id: 'an1', kind: 'traffic_spike', severity: 'warning', startedAt: new Date(now - 40 * 60_000).toISOString(), endedAt: null, target: { type: server.type, id: server.id, label: server.label }, metric: 'requests_per_min', value: 4120, baseline: 780, explanationKey: { key: 'cc.anomaly.explain.traffic_spike', params: { factor: 5.3 } } as never, explanation: null },
    { id: 'an2', kind: 'new_origin', severity: 'info', startedAt: new Date(now - 95 * 60_000).toISOString(), endedAt: null, target: { type: 'origin', id: org.id, label: org.id }, metric: 'blocked', value: org.blocked, baseline: 0, explanationKey: { key: 'cc.anomaly.explain.new_origin', params: { country: org.country } } as never, explanation: null },
    { id: 'an3', kind: 'ban_burst', severity: 'critical', startedAt: new Date(now - 12 * 60_000).toISOString(), endedAt: null, target: { type: dom.type, id: dom.id, label: dom.label }, metric: 'bans_per_hour', value: 38, baseline: 4, explanationKey: { key: 'cc.anomaly.explain.ban_burst', params: { count: 38 } } as never, explanation: null },
  ]
}

export function demoCapacity(topo: DemoTopo): CapacityRow[] {
  const r = rng(11)
  return topo.servers.map((s, i) => {
    const mk = (resource: 'cpu' | 'memory' | 'disk', unit: 'cores' | 'MB' | 'GB', total: number, reserve: number, over: number, allocPct: number, usedPct: number) => {
      const allocatable = total * over - reserve
      const allocated = Math.round(allocatable * allocPct)
      const used = Math.round(total * usedPct)
      const ratio = allocated / allocatable
      return { resource, unit, total, systemReserved: reserve, allocated, used, overcommitRatio: over, allocatable, warnAtPct: 80, status: ratio >= 1 ? 'critical' : ratio >= 0.8 ? 'warning' : 'ok' } as S['NodeCapacityResource']
    }
    const hot = i === 1 ? 0.18 : 0
    return {
      nodeId: s.id.replace(/^server:/, ''), name: s.label,
      capacity: { nodeId: s.id, resources: [
        mk('cpu', 'cores', 16, 2, 1.5, 0.55 + hot + r() * 0.2, 0.3 + r() * 0.4),
        mk('memory', 'MB', 65536, 4096, 1, 0.5 + hot * 1.5 + r() * 0.25, 0.45 + r() * 0.3),
        mk('disk', 'GB', 1800, 120, 1, 0.4 + r() * 0.3, 0.35 + r() * 0.3),
      ] },
    }
  })
}

export function demoVulns(): Vuln[] {
  const mk = (id: string, title: string, severity: Vuln['severity'], kev: boolean, score: number, affected: number, fixed: string | null): Vuln => ({
    id, title, severity, status: 'open', kev, cvss: { score, vector: '', version: '3.1' }, epss: { score: kev ? 0.91 : 0.12, percentile: 0.9 }, priority: kev ? 'urgent' : 'high', components: [],
    fixedVersion: fixed, affected: { nodes: 1, projects: affected, services: affected, total: affected }, summaryKey: { key: 'vulnerability.summary' } as never,
  }) as Vuln
  return [
    mk('CVE-2026-21001', 'OpenSSL: Pufferüberlauf im QUIC-Handshake', 'critical', true, 9.8, 7, '3.0.15-1'),
    mk('CVE-2026-18322', 'PHP-FPM: Remote Code Execution über FastCGI', 'critical', true, 9.1, 4, '8.3.14'),
    mk('CVE-2026-15500', 'WordPress-Plugin „Forms Pro“: SQL-Injection', 'critical', false, 9.0, 3, '4.2.1'),
    mk('CVE-2026-12044', 'nginx: HTTP/3-Header-Smuggling', 'high', false, 8.2, 5, '1.27.3'),
    mk('CVE-2026-11980', 'Node.js: Pfadüberschreitung in undici', 'high', false, 7.5, 9, '22.11.1'),
    mk('CVE-2026-10211', 'curl: Zertifikatsprüfung unvollständig', 'high', false, 7.4, 12, '8.11.0'),
  ]
}

export function demoHealth(topo: DemoTopo): HealthData {
  const now = Date.now()
  const day = 86_400_000
  return {
    monitors: topo.targets.filter((t) => t.type === 'domain').slice(0, 10).map((t, i) => ({ id: `m${i}`, name: t.label, status: i === 2 ? 'down' : i === 5 ? 'degraded' : 'up', uptime24h: i === 2 ? 91.2 : i === 5 ? 99.1 : 99.9 + (i % 3) / 100, lastCheckAt: new Date(now - 40_000).toISOString() })),
    certs: [3, 9, 17, 29, 41, 60, 74].map((d, i) => ({ id: `c${i}`, host: topo.targets[(i * 2 + 1) % topo.targets.length]!.label, notAfter: new Date(now + d * day).toISOString(), status: 'issued' })),
    backups: topo.servers.map((s, i) => ({ id: `b${i}`, label: s.label, status: i === 1 ? 'failed' : 'ready', createdAt: new Date(now - (i === 1 ? 3 : 0.2) * day).toISOString(), restoreTestResult: i === 2 ? null : i === 1 ? 'failed' : 'passed', restoreTestedAt: i === 2 ? null : new Date(now - 5 * day).toISOString() })),
    nodes: topo.servers.map((s, i) => ({ id: s.id, name: s.label, status: i === 2 ? 'draining' : 'online', healthy: i === 1 ? false : true, uptimeSeconds: day * (9 + i * 4) / 1000 })),
  }
}

export function demoReport(topo: DemoTopo, map: ThreatMap, range: Range): SituationReport {
  const top = [...map.origins].sort((a, b) => b.blocked - a.blocked)[0]!
  const srv = topo.targets.find((t) => t.type === 'node') ?? topo.targets[0]!
  const dom = topo.targets.find((t) => t.type === 'domain') ?? srv
  return {
    generatedAt: new Date().toISOString(), range, cached: false, confidence: 'medium', dataNote: 'aggregated_only',
    model: { id: 'demo-local', displayName: 'Lokales Modell (Demo)', location: 'local' },
    summary: `Im Zeitraum wurden ${map.totals.blocked?.toLocaleString('de-DE')} Angriffe blockiert, überwiegend automatisierte Scans aus ${top.country}. Auf ${srv.label} ist der Datenverkehr ungewöhnlich hoch; für ${dom.label} gab es einen Schub an Sperren.`,
    highlights: [
      { severity: 'warning', title: `Verkehrsspitze auf ${srv.label}`, explanation: 'Der Verkehr liegt etwa fünfmal über der üblichen Menge für diese Stunde. Fast alles stammt aus wenigen Netzen und wurde von der WAF abgefangen.',
        evidence: [{ kind: 'metric', ref: `target:${topoIdOf(srv.type, srv.id)}`, text: '4120 Anfragen/min statt 780' }, { kind: 'event', ref: `origin:${top.id}`, text: `Hauptquelle ${top.id}` }],
        targets: [{ type: srv.type, id: srv.id }],
        suggestedPlan: { action: 'ips.ban', steps: [{ key: 'plan.ips.ban', params: { target: top.id } }], destructive: false, call: { operationId: 'createIpsDecision', method: 'POST', path: '/system/intrusion-prevention/decisions', body: { target: '203.0.113.0/24', durationSeconds: 86400, reason: 'Lagebericht: Scan-Welle' } } } as never },
      { severity: 'critical', title: `Sperr-Welle bei ${dom.label}`, explanation: 'Innerhalb von zwölf Minuten wurden 38 Adressen gesperrt, deutlich mehr als sonst (4). Das passt zu einem Anmelde-Angriff.',
        evidence: [{ kind: 'event', ref: `target:${topoIdOf(dom.type, dom.id)}`, text: '38 Sperren in 12 Minuten' }], targets: [{ type: dom.type, id: dom.id }], suggestedPlan: null },
    ],
  }
}

export function demoAnswer(question: string): S['AssistantAnswer'] {
  return {
    answer: `Demo-Antwort zu „${question}“: Die Lage ist ruhig bis auf eine Verkehrsspitze, die die WAF vollständig abfängt. Es besteht kein Handlungsbedarf, solange die Sperrrate nicht weiter steigt.`,
    evidence: [], plan: null, model: { id: 'demo-local', displayName: 'Lokales Modell (Demo)', location: 'local' },
  } as S['AssistantAnswer']
}

export type { Kind }
