import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api, unwrap, query } from './useApi'
import { getToken } from '@/api/client'
import type { S } from '@/api/types'

export type MetricId = 'cpu' | 'memory' | 'disk'
export type LevelStatus = 'ok' | 'warning' | 'critical' | 'unknown'

export interface NodeLive {
  id: string
  name: string
  online: boolean
  cells: number
  /** Current percentages (null = not measured yet) */
  now: Record<MetricId, number | null>
  /** Last samples per metric, oldest first (client-side window) */
  history: Record<MetricId, number[]>
}

export const WARN_AT = 80
export const CRITICAL_AT = 95
/** ≥ 95 % critical, ≥ 80 % warning; text and icon accompany the colour wherever this is shown. */
export function levelOf(pct: number | null | undefined): LevelStatus {
  if (pct == null) return 'unknown'
  return pct >= CRITICAL_AT ? 'critical' : pct >= WARN_AT ? 'warning' : 'ok'
}

const POLL_MS = 5_000
const WINDOW = 60 // 60 samples x 5 s = 5 minutes
const METRICS: MetricId[] = ['cpu', 'memory', 'disk']

function empty(): NodeLive['history'] { return { cpu: [], memory: [], disk: [] } }

/**
 * Live utilisation per server. Prefers the SSE stream `GET /metrics/live` (`MetricLiveSample`); while the backend answers
 * 501/404 or the stream fails, it falls back to polling `GET /system/nodes` every 5 s (memory only). Polling pauses
 * while the tab is hidden. History (about 5 minutes) is kept in memory only.
 */
export function useLiveMetrics() {
  const nodes = ref<NodeLive[]>([])
  const source = ref<'sse' | 'poll'>('poll')
  const error = ref('')
  const loaded = ref(false)
  let timer: ReturnType<typeof setInterval> | undefined
  let abort: AbortController | undefined
  let stopped = false

  function upsert(id: string, name: string, patch: Partial<NodeLive>, values: Partial<Record<MetricId, number | null>>) {
    let n = nodes.value.find((x) => x.id === id)
    if (!n) {
      n = { id, name, online: true, cells: 0, now: { cpu: null, memory: null, disk: null }, history: empty() }
      nodes.value = [...nodes.value, n]
    }
    Object.assign(n, patch, { name: name || n.name })
    for (const m of METRICS) {
      const v = values[m]
      if (v == null) continue
      n.now[m] = v
      n.history[m] = [...n.history[m], v].slice(-WINDOW)
    }
    nodes.value = [...nodes.value]
  }

  async function poll() {
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return
    try {
      const page = await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 24, sort: 'name' }) } }))
      for (const n of page.items) {
        const mem = n.memoryTotalMB ? Math.round(((n.memoryUsedMB ?? 0) / n.memoryTotalMB) * 100) : null
        upsert(n.id, n.name, { online: n.status === 'online', cells: n.cells ?? 0 }, { memory: mem })
      }
      error.value = ''
      loaded.value = true
    } catch (e) { error.value = e instanceof Error ? e.message : String(e); loaded.value = true }
  }

  function startPolling() {
    source.value = 'poll'
    void poll()
    timer = setInterval(() => { if (document.visibilityState !== 'hidden') void poll() }, POLL_MS)
  }

  function onSample(s: S['MetricLiveSample']) {
    if (s.scope !== 'node') return
    const v: Partial<Record<MetricId, number | null>> = {}
    for (const x of s.values) if ((METRICS as string[]).includes(x.metric)) v[x.metric as MetricId] = x.pct == null ? null : Math.round(x.pct)
    upsert(s.id, s.label ?? s.id, {}, v)
    loaded.value = true
  }

  /** Reads the SSE stream with fetch (EventSource cannot send the bearer token). Resolves false when the stream is unavailable. */
  async function stream(): Promise<boolean> {
    abort = new AbortController()
    const token = getToken()
    try {
      const res = await fetch('/api/v1/metrics/live?scope=node&metrics=cpu,memory,disk&intervalSeconds=5', {
        headers: { Accept: 'text/event-stream', ...(token ? { Authorization: `Bearer ${token}` } : {}) }, signal: abort.signal,
      })
      if (!res.ok || !res.body || !(res.headers.get('content-type') ?? '').includes('text/event-stream')) return false
      source.value = 'sse'
      const reader = res.body.getReader()
      const dec = new TextDecoder()
      let buf = ''
      for (;;) {
        const { value, done } = await reader.read()
        if (done) return !stopped ? false : true
        buf += dec.decode(value, { stream: true })
        let i: number
        while ((i = buf.indexOf('\n\n')) >= 0) {
          const block = buf.slice(0, i)
          buf = buf.slice(i + 2)
          const ev = /^event: (.+)$/m.exec(block)?.[1]
          const data = /^data: (.+)$/m.exec(block)?.[1]
          if (ev === 'sample' && data) { try { onSample(JSON.parse(data) as S['MetricLiveSample']) } catch { /* ignore a broken frame */ } }
          if (ev === 'end') return false
        }
      }
    } catch { return false }
  }

  onMounted(async () => {
    // Node names/cells come from the node list in every case; the stream only adds CPU/disk and live values.
    await poll()
    if (stopped) return
    const ok = await stream()
    if (!ok && !stopped) startPolling()
  })
  onBeforeUnmount(() => { stopped = true; clearInterval(timer); abort?.abort() })

  const sorted = computed(() => [...nodes.value].sort((a, b) => a.name.localeCompare(b.name)))
  /** "Erneut laden" of the error card */
  const retry = () => { error.value = ''; void poll() }
  return { nodes: sorted, source, error, loaded, retry }
}
