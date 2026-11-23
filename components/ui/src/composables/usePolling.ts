import { onMounted, onUnmounted } from 'vue'

/** Calls `fn` immediately and then every `intervalMs` until unmounted or stopped. */
export function usePolling(fn: () => Promise<unknown> | unknown, intervalMs: number) {
  let timer: ReturnType<typeof setInterval> | undefined
  let busy = false

  async function tick() {
    if (busy) return
    busy = true
    try { await fn() } finally { busy = false }
  }
  function stop() { clearInterval(timer); timer = undefined }
  function start() { if (!timer) timer = setInterval(tick, intervalMs) }

  onMounted(() => { void tick(); start() })
  onUnmounted(stop)
  return { stop, start, refresh: tick }
}
