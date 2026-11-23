import { describe, expect, it } from 'vitest'
import { MAP_H, MAP_W, equalEarthRaw, project, unproject } from '../components/world/geo/projection'
import { countryShapes, decodeArcs } from '../components/world/geo/topo'
import { aggregateOrigins, bubbleRadius, flowLines, heatRows } from '../components/world/data/flows'
import { parseSse, openSse } from '../components/world/data/sse'
import { pushEvent, matchesFeed } from '../components/world/data/feed'
import { demoThreatMap, demoTopoOf } from '../components/world/data/demo'
import { resolveSource } from '../composables/useWorldData'
import { ApiError } from '../composables/useApi'
import { escapeStep, handleEscape } from '../composables/useWorldKeys'
import type { LiveEvent, ThreatMap } from '../components/world/data/model'

describe('geo projection (Equal Earth)', () => {
  it('maps known coordinates', () => {
    const [cx, cy] = project(0, 0)
    expect(cx).toBeCloseTo(MAP_W / 2, 6)
    expect(cy).toBeCloseTo(MAP_H / 2, 6)
    expect(project(180, 0)[0]).toBeCloseTo(MAP_W, 4)
    expect(project(-180, 0)[0]).toBeCloseTo(0, 4)
    expect(project(0, 90)[1]).toBeCloseTo(0, 0) // MAP_H is rounded to whole units
    // published constants of the projection: width/height ratio ~ 2.05
    expect(MAP_W / MAP_H).toBeGreaterThan(2.0)
    expect(MAP_W / MAP_H).toBeLessThan(2.1)
    expect(equalEarthRaw(180, 0)[0]).toBeCloseTo(2.7066, 3)
  })
  it('puts Frankfurt east of Greenwich and north of the equator', () => {
    const [x, y] = project(8.68, 50.11)
    expect(x).toBeGreaterThan(MAP_W / 2)
    expect(y).toBeLessThan(MAP_H / 2)
  })
  it('round-trips through unproject', () => {
    for (const [lon, lat] of [[8.68, 50.11], [-74, 40.7], [139.7, 35.7], [-58.4, -34.6], [151.2, -33.9]] as const) {
      const [x, y] = project(lon, lat)
      const [lo, la] = unproject(x, y)
      expect(lo).toBeCloseTo(lon, 3)
      expect(la).toBeCloseTo(lat, 3)
    }
  })
  it('decodes the shipped Natural Earth topology into country paths', () => {
    const shapes = countryShapes()
    expect(shapes.length).toBeGreaterThan(150)
    expect(shapes.find((s) => s.name === 'Germany')?.d.startsWith('M')).toBe(true)
    const dec = decodeArcs({ transform: { scale: [1, 1], translate: [10, 20] }, arcs: [[[0, 0], [1, 2], [1, 1]]] })
    expect(dec[0]).toEqual([[10, 20], [11, 22], [12, 23]])
  })
})

const map = (): ThreatMap => ({
  generatedAt: '', range: '24h', totals: {}, timeline: [],
  origins: [
    { id: 'CN-AS1', country: 'CN', asn: 1, lat: 35, lon: 103, requests: 100, blocked: 80, bans: 2, topRules: [{ ruleId: '942100', count: 5 }] },
    { id: 'RU-AS2', country: 'RU', asn: 2, lat: 61, lon: 99, requests: 50, blocked: 40, bans: 0, topRules: [{ ruleId: '942100', count: 3 }, { ruleId: '941100', count: 1 }] },
    { id: 'US-AS3', country: 'US', asn: 3, lat: 39, lon: -98, requests: 10, blocked: 5, bans: 0 },
  ],
  targets: [
    { type: 'node', id: 'a', label: 'atlas', blocked: 10, detected: 4, bans: 1, cves: { critical: 1, high: 2 }, malware: 1 },
    { type: 'domain', id: 'd1', label: 'shop.example', blocked: 50, detected: 1, bans: 0 },
  ],
  flows: [
    { originId: 'CN-AS1', targetType: 'domain', targetId: 'd1', kind: 'waf', count: 60 },
    { originId: 'CN-AS1', targetType: 'node', targetId: 'a', kind: 'login', count: 20 },
    { originId: 'RU-AS2', targetType: 'node', targetId: 'a', kind: 'scan', count: 30 },
  ],
})
const serverOf = (id: string) => (id === 'domain:d1' ? 'server:a' : id === 'server:a' ? 'server:a' : undefined)

describe('flow aggregation', () => {
  it('sums flows per origin and sorts by volume', () => {
    const o = aggregateOrigins(map(), { kinds: [], serverId: null }, serverOf)
    expect(o.map((x) => x.id)).toEqual(['CN-AS1', 'RU-AS2', 'US-AS3'])
    expect(o[0]!.volume).toBe(80)
    expect(o[0]!.byKind.waf).toBe(60)
    expect(o[2]!.volume).toBe(10) // no flows: keeps its own total when unfiltered
  })
  it('filters by kind and server', () => {
    const byKind = aggregateOrigins(map(), { kinds: ['scan'], serverId: null }, serverOf)
    expect(byKind.map((x) => x.id)).toEqual(['RU-AS2'])
    const bySrv = aggregateOrigins(map(), { kinds: [], serverId: 'server:other' }, serverOf)
    expect(bySrv).toEqual([])
  })
  it('limits and ranks flow lines, scales bubbles by area', () => {
    const l = flowLines(map(), { kinds: [], serverId: null }, serverOf, 2)
    expect(l).toHaveLength(2)
    expect(l[0]!.count).toBe(60)
    expect(l[0]!.targetId).toBe('domain:d1')
    expect(bubbleRadius(100, 100, 3, 20)).toBe(20)
    expect(bubbleRadius(25, 100, 3, 20)).toBeCloseTo(3 + 17 * 0.5, 6)
    expect(heatRows(map()).find((r) => r.id === 'server:a')!.values.cves).toBe(3)
  })
  it('demo data: ~300 origins, flows reference existing origins and targets', () => {
    const topo = demoTopoOf(undefined)
    const m = demoThreatMap(topo, '24h', 300)
    expect(m.origins).toHaveLength(300)
    const ids = new Set(m.origins.map((o) => o.id))
    expect(m.flows.every((f) => ids.has(f.originId))).toBe(true)
    expect(m.attribution).toContain('DB-IP')
  })
})

describe('SSE parsing and resume', () => {
  it('parses blocks, ignores comments and keeps the rest', () => {
    const r = parseSse(': hb\n\nid: 7\nevent: waf.blocked\ndata: {"a":1}\n\nid: 8\nevent: sum')
    expect(r.messages).toEqual([{ id: '7', event: 'waf.blocked', data: '{"a":1}' }])
    expect(r.rest).toBe('id: 8\nevent: sum')
  })

  const stream = (chunks: string[]) => new Response(new ReadableStream({ start(c) { for (const x of chunks) c.enqueue(new TextEncoder().encode(x)); c.close() } }), { status: 200, headers: { 'content-type': 'text/event-stream' } })

  it('reconnects with Last-Event-ID and the lastEventId query', async () => {
    const calls: { url: string; last: string | null }[] = []
    const got: string[] = []
    let n = 0
    await new Promise<void>((resolve) => {
      const c = openSse({
        url: (last) => `/x${last ? `?lastEventId=${last}` : ''}`,
        delay: () => 0,
        fetchFn: (async (url: string, init: RequestInit) => {
          calls.push({ url, last: (init.headers as Record<string, string>)['Last-Event-ID'] ?? null })
          n++
          if (n === 1) return stream(['id: 1\nevent: waf.blocked\ndata: {}\n\nid: 2\nevent: waf.blocked\ndata: {}\n\n'])
          return stream(['id: 3\nevent: waf.blocked\ndata: {}\n\n', 'event: end\ndata: {}\n\n'])
        }) as never,
        onMessage: (m) => got.push(m.id ?? ''),
        onState: (s) => { if (s === 'closed') resolve() },
      })
      void c
    })
    expect(calls[0]).toEqual({ url: '/x', last: null })
    expect(calls[1]).toEqual({ url: '/x?lastEventId=2', last: '2' })
    expect(got).toEqual(['1', '2', '3'])
  })

  it('stops without retrying when the endpoint is not available (501)', async () => {
    let n = 0
    const states: string[] = []
    await new Promise<void>((resolve) => {
      openSse({ url: () => '/x', delay: () => 0, fetchFn: (async () => { n++; return new Response('{}', { status: 501, headers: { 'content-type': 'application/problem+json' } }) }) as never, onMessage: () => {}, onState: (s) => { states.push(s); if (s === 'unavailable') resolve() } })
    })
    expect(n).toBe(1)
    expect(states).toContain('unavailable')
  })
})

describe('live feed', () => {
  const ev = (o: Partial<LiveEvent> = {}): LiveEvent => ({ type: 'waf.blocked', time: '2026-01-01T00:00:00Z', severity: 'info', target: { type: 'domain', id: 'd1', label: 'shop' }, origin: { country: 'CN', asn: 1 }, ruleId: '942100', ...o })
  it('collapses equal events within 5 s into one counted row', () => {
    let rows = pushEvent([], '1', ev(), 1000)
    rows = pushEvent(rows, '2', ev(), 2000)
    rows = pushEvent(rows, '3', ev(), 3000)
    expect(rows).toHaveLength(1)
    expect(rows[0]!.count).toBe(3)
    rows = pushEvent(rows, '4', ev(), 20_000)
    expect(rows).toHaveLength(2)
    expect(pushEvent(rows, '5', ev({ type: 'heartbeat' }), 21_000)).toHaveLength(2)
  })
  it('filters by severity, kind and server', () => {
    const row = pushEvent([], '1', ev({ severity: 'warning' }), 0)[0]!
    expect(matchesFeed(row, { kinds: [], minSeverity: 'critical', serverId: null, q: '' })).toBe(false)
    expect(matchesFeed(row, { kinds: ['ips'], minSeverity: 'info', serverId: null, q: '' })).toBe(false)
    expect(matchesFeed(row, { kinds: ['waf'], minSeverity: 'info', serverId: 'server:a', q: '' }, serverOf)).toBe(true)
    expect(matchesFeed(row, { kinds: [], minSeverity: 'info', serverId: 'server:b', q: '' }, serverOf)).toBe(false)
  })
})

describe('demo / real switching per widget', () => {
  it('501 shows "Daten folgen" without demo and demo data with demo', () => {
    const e501 = new ApiError({ type: 'about:blank', status: 501, title: 'n', code: 'feature.not_available' })
    expect(resolveSource(e501, false)).toBe('pending')
    expect(resolveSource(e501, true)).toBe('demo')
    expect(resolveSource(new ApiError({ type: 'about:blank', status: 500, title: 'x', code: 'e' }), false)).toBe('error')
    expect(resolveSource(new Error('net'), true)).toBe('demo')
  })
})

describe('keyboard: Esc', () => {
  it('walks search -> selection -> ai -> back', () => {
    expect(escapeStep({ searchOpen: true, hasSelection: true, aiOpen: true })).toBe('search')
    expect(escapeStep({ searchOpen: false, hasSelection: true, aiOpen: true })).toBe('selection')
    expect(escapeStep({ searchOpen: false, hasSelection: false, aiOpen: true })).toBe('ai')
    expect(escapeStep({ searchOpen: false, hasSelection: false, aiOpen: false })).toBe('back')
  })
  it('Esc returns to the panel when nothing else is open, and is ignored while a dialog is open', () => {
    const calls: string[] = []
    const on = { search: () => calls.push('search'), selection: () => calls.push('selection'), ai: () => calls.push('ai'), back: () => calls.push('back') }
    const ev = (key = 'Escape') => ({ key, defaultPrevented: false, ctrlKey: false, metaKey: false, altKey: false, target: null, preventDefault: () => {} })
    const idle = { searchOpen: false, hasSelection: false, aiOpen: false }
    expect(handleEscape(ev(), idle, on)).toBe('back')
    expect(handleEscape(ev(), { ...idle, hasSelection: true }, on)).toBe('selection')
    expect(handleEscape(ev(), idle, on, true)).toBeNull()
    expect(handleEscape(ev('a'), idle, on)).toBeNull()
    expect(calls).toEqual(['back', 'selection'])
  })
})
