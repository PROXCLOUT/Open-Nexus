import { computed, onBeforeUnmount, ref, shallowRef, watch, type Ref } from 'vue'
import { api, unwrap, query } from './useApi'
import { getToken } from '@/api/client'
import { combine, deltaPct, summarize, type MetricName, type Point, type RangeId } from '@/utils/metrics'
import type { S } from '@/api/types'

export type UtilScope = 'node' | 'subscription' | 'project' | 'environment' | 'service'

export interface MetricView {
  metric: MetricName
  /** Unit of `points` (`percent` when a capacity is known: cpu, memory and disk are shown as share of the capacity) */
  unit: string
  points: Point[]
  current: number | null
  /** Relative change of the current value against the start of the range, in percent */
  delta: number | null
  min: number | null
  max: number | null
  avg: number | null
  /** Sum of the limits of all targets in the native unit (null = unknown) */
  capacity: number | null
  nativeUnit: string
  /** Current absolute value in the native unit */
  absolute: number | null
}

const SHARE: MetricName[] = ['cpu', 'memory', 'disk']
const MAX_POINTS = 240

/**
 * Time series of one or several targets (all nodes, all subscriptions of the customer, a few services) over a range.
 * cpu/memory/disk are summed over the targets and shown as a share of their summed capacity; network and requests are summed.
 * Live: the SSE stream `GET /metrics/live` updates the current value every few seconds and, on the 1 h range, extends the line.
 * Without SSE (501/404, no stream) the view refreshes by polling `GET /metrics/series` every 30 s.
 */
export function useUtilization(opts: { scope: UtilScope; ids: Ref<string[]>; range: Ref<RangeId>; metrics: MetricName[]; live?: boolean }) {
  const series = shallowRef<Record<string, MetricView>>({})
  const loading = ref(false)
  const error = ref('')
  const live = ref<'sse' | 'poll' | 'off'>('off')
  let abort: AbortController | undefined
  let timer: ReturnType<typeof setInterval> | undefined
  let generation = 0

  async function load(silent = false) {
    const ids = opts.ids.value
    if (!ids.length) { series.value = {}; return }
    const run = ++generation
    if (!silent) loading.value = true
    try {
      const per = await Promise.all(ids.map((id) => unwrap(api.GET('/metrics/series', {
        params: { query: query({ scope: opts.scope, id, metrics: opts.metrics.join(','), range: opts.range.value, maxPoints: MAX_POINTS }) as never },
      })).catch(() => null)))
      if (run !== generation) return
      const ok = per.filter((r): r is S['MetricSeriesResponse'] => r !== null)
      if (!ok.length && per.length) throw new Error('metrics unavailable')
      const next: Record<string, MetricView> = {}
      for (const metric of opts.metrics) {
        const found = ok.flatMap((r) => r.series.filter((s) => s.metric === metric))
        if (!found.length) continue
        const how = metric === 'latency_p95' ? 'mean' : 'sum'
        let points = combine(found.map((s) => s.points as Point[]), how)
        const capacity = SHARE.includes(metric) && found.every((s) => s.limit) ? found.reduce((a, s) => a + (s.limit ?? 0), 0) : null
        const native = found[0].unit
        const abs = summarize(points)
        if (capacity) points = points.map(([t, v]) => [t, v === null ? null : Math.round((v / capacity) * 1000) / 10] as Point)
        const sum = summarize(points)
        const firstReal = points.find((p) => p[1] !== null)?.[1] ?? null
        next[metric] = {
          metric, unit: capacity ? 'percent' : native, nativeUnit: native, points, capacity, absolute: abs.current,
          current: sum.current, min: sum.min, max: sum.max, avg: sum.avg, delta: deltaPct(sum.current, firstReal),
        }
      }
      series.value = next
      error.value = ''
    } catch (e) { if (run === generation) error.value = e instanceof Error ? e.message : String(e) } finally { if (run === generation) loading.value = false }
  }

  // Live values per target, summed
  const samples = new Map<string, Map<string, { value: number | null; limit: number | null }>>()
  function onSample(s: S['MetricLiveSample']) {
    const m = new Map<string, { value: number | null; limit: number | null }>()
    for (const v of s.values) m.set(v.metric, { value: v.value ?? null, limit: v.limit ?? null })
    samples.set(s.id, m)
    const cur = { ...series.value }
    for (const metric of opts.metrics) {
      const view = cur[metric]
      if (!view) continue
      let total = 0
      let cap = 0
      let any = false
      for (const t of samples.values()) { const x = t.get(metric); if (x?.value != null) { total += x.value; cap += x.limit ?? 0; any = true } }
      if (!any) continue
      const value = view.capacity && cap ? Math.round((total / cap) * 1000) / 10 : total
      const t0 = s.t
      const tail = view.points[view.points.length - 1]
      const points = opts.range.value === '1h' && (!tail || t0 > tail[0] + 4) ? [...view.points.slice(-MAX_POINTS + 1), [t0, value] as Point] : view.points
      cur[metric] = { ...view, points, current: value, absolute: total, delta: deltaPct(value, points.find((p) => p[1] !== null)?.[1] ?? null) }
    }
    series.value = cur
  }

  async function stream() {
    if (!opts.live || !opts.ids.value.length) return
    abort?.abort()
    abort = new AbortController()
    const token = getToken()
    const url = `/api/v1/metrics/live?scope=${opts.scope}&ids=${encodeURIComponent(opts.ids.value.slice(0, 50).join(','))}&metrics=${opts.metrics.filter((m) => m !== 'requests').join(',')}&intervalSeconds=5`
    try {
      const res = await fetch(url, { headers: { Accept: 'text/event-stream', ...(token ? { Authorization: `Bearer ${token}` } : {}) }, signal: abort.signal })
      if (!res.ok || !res.body || !(res.headers.get('content-type') ?? '').includes('text/event-stream')) return startPolling()
      live.value = 'sse'
      const reader = res.body.getReader()
      const dec = new TextDecoder()
      let buf = ''
      for (;;) {
        const { value, done } = await reader.read()
        if (done) break
        buf += dec.decode(value, { stream: true })
        let i: number
        while ((i = buf.indexOf('\n\n')) >= 0) {
          const block = buf.slice(0, i)
          buf = buf.slice(i + 2)
          const ev = /^event: (.+)$/m.exec(block)?.[1]
          const data = /^data: (.+)$/m.exec(block)?.[1]
          if (ev === 'sample' && data) { try { onSample(JSON.parse(data) as S['MetricLiveSample']) } catch { /* broken frame */ } }
          if (ev === 'end') { buf = ''; break }
        }
      }
      if (!abort.signal.aborted) setTimeout(() => void stream(), 3000) // the server ends long streams on purpose: reconnect
    } catch { if (!abort?.signal.aborted) startPolling() }
  }
  function startPolling() {
    live.value = 'poll'
    clearInterval(timer)
    timer = setInterval(() => { if (document.visibilityState !== 'hidden') void load(true) }, 30_000)
  }

  watch([() => opts.ids.value.join(','), opts.range], () => { samples.clear(); void load() }, { immediate: true })
  watch(() => opts.ids.value.join(','), () => { if (opts.live) { clearInterval(timer); void stream() } }, { immediate: true })
  onBeforeUnmount(() => { generation++; abort?.abort(); clearInterval(timer) })

  const ready = computed(() => Object.keys(series.value).length > 0)
  return { series, loading, error, live, ready, reload: () => load() }
}
