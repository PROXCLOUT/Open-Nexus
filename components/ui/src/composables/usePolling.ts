import { onMounted, onUnmounted } from 'vue'

const hidden = () => typeof document !== 'undefined' && document.visibilityState === 'hidden'

/**
 * Calls `fn` immediately and then every `intervalMs` until unmounted or stopped.
 * Ticks are skipped while the tab is hidden; on return to the tab one refresh runs at once.
 */
export function usePolling(fn: () => Promise<unknown> | unknown, intervalMs: number) {
  let timer: ReturnType<typeof setInterval> | undefined
  let busy = false

  async function tick() {
    if (busy) return
    busy = true
    try { await fn() } finally { busy = false }
  }
  function onTimer() { if (!hidden()) void tick() }
  function onVisible() { if (!hidden() && timer) void tick() }
  function stop() { clearInterval(timer); timer = undefined }
  function start() { if (!timer) timer = setInterval(onTimer, intervalMs) }

  onMounted(() => {
    void tick()
    start()
    document.addEventListener('visibilitychange', onVisible)
  })
  onUnmounted(() => { stop(); document.removeEventListener('visibilitychange', onVisible) })
  return { stop, start, refresh: tick }
}
