import { computed, onBeforeUnmount, ref, shallowRef, type Ref } from 'vue'
import { getToken } from '@/api/client'
import { pushEvent, type FeedRow } from '@/components/world/data/feed'
import type { LiveEvent, Source, ThreatOrigin } from '@/components/world/data/model'
import { demoEvent, rng } from '@/components/world/data/demo'
import type { DemoTopo } from '@/components/world/data/model'
import { openSse, type SseState } from '@/components/world/data/sse'

export interface LiveFeedOptions { demoOn: Ref<boolean>; topo: () => DemoTopo; origins: () => ThreatOrigin[] }

/**
 * Live security events: `GET /security/live` (SSE, resume via Last-Event-ID); falls back to synthetic events in demo mode
 * when the endpoint is not available. Pausing buffers events (counter) instead of dropping them.
 */
export function useLiveFeed(o: LiveFeedOptions) {
  const rows = shallowRef<FeedRow[]>([])
  const paused = ref(false)
  const buffered = ref(0)
  const source = ref<Source>('loading')
  const state = ref<SseState>('connecting')
  const listeners = new Set<(e: LiveEvent) => void>()
  let queue: { id: string; ev: LiveEvent }[] = []
  let seq = 0
  let demoTimer: ReturnType<typeof setInterval> | undefined
  let conn: ReturnType<typeof openSse> | undefined
  const r = rng(2026)

  function accept(id: string, ev: LiveEvent) {
    if (paused.value) { queue.push({ id, ev }); buffered.value = queue.length; if (queue.length > 500) queue.shift(); return }
    rows.value = pushEvent(rows.value, id, ev, Date.now())
    if (ev.type !== 'summary' && ev.type !== 'heartbeat') for (const l of listeners) l(ev)
  }
  function resume() {
    paused.value = false
    const q = queue
    queue = []
    buffered.value = 0
    for (const { id, ev } of q) accept(id, ev)
  }
  function togglePause() { if (paused.value) resume(); else paused.value = true }

  function startDemo() {
    stopDemo()
    source.value = 'demo'
    // seed rows so the rail is not empty on first paint
    const topo = o.topo()
    const origins = o.origins()
    const tick = () => {
      const t = o.topo(), os = o.origins()
      if (!os.length || !t.targets.length) return
      const n = 1 + Math.floor(r() * 2)
      for (let i = 0; i < n; i++) accept(`d${++seq}`, demoEvent(t, os, r))
      if (r() < 0.12) {
        // a burst: the same rule from the same origin; the feed collapses it into one summary row
        const base = demoEvent(t, os, r)
        base.type = 'waf.blocked'
        for (let i = 0; i < 7; i++) accept(`d${++seq}`, { ...base, time: new Date().toISOString() })
      }
    }
    if (origins.length && topo.targets.length) for (let i = 0; i < 8; i++) accept(`d${++seq}`, demoEvent(topo, origins, r, Date.now() - (8 - i) * 6000))
    demoTimer = setInterval(tick, 1400)
  }
  function stopDemo() { clearInterval(demoTimer); demoTimer = undefined }

  function connect() {
    conn?.close()
    stopDemo()
    conn = openSse({
      url: (last) => `/api/v1/security/live${last ? `?lastEventId=${encodeURIComponent(last)}` : ''}`,
      headers: (): Record<string, string> => { const tk = getToken(); return tk ? { Authorization: `Bearer ${tk}` } : {} },
      onMessage: (m) => {
        if (!m.data || m.event === 'heartbeat') return
        try { accept(m.id ?? `s${++seq}`, JSON.parse(m.data) as LiveEvent) } catch { /* ignore a broken frame */ }
      },
      onState: (s) => {
        state.value = s
        if (s === 'open') { source.value = 'live'; stopDemo() }
        if (s === 'unavailable') { if (o.demoOn.value) startDemo(); else source.value = 'pending' }
      },
    })
  }
  function start() { connect() }
  function stop() { conn?.close(); stopDemo() }
  onBeforeUnmount(stop)

  const onEvent = (fn: (e: LiveEvent) => void) => { listeners.add(fn); return () => listeners.delete(fn) }
  return { rows, paused, buffered, source, state, start, stop, togglePause, onEvent, count: computed(() => rows.value.length), startDemo }
}
