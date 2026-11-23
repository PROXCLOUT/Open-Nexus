import { onBeforeUnmount, ref, shallowRef, watch, type Ref } from 'vue'
import { ApiError } from './useApi'
import type { Source } from '@/components/world/data/model'

export interface WidgetOptions<T> {
  /** Real endpoint; resolves with the data, throws ApiError (501 = not available yet) */
  real: () => Promise<T>
  /** Synthetic data (only used while demo mode is on) */
  demo: () => T | undefined
  /** Reload when this changes (filters, selection of range, topology...) */
  deps: () => unknown
  demoOn: Ref<boolean>
  everyMs?: number
}

/** Per-widget decision: real data wins as soon as the endpoint answers 200; otherwise demo (if on) or "Daten folgen". */
export function resolveSource(err: unknown, demoOn: boolean): Source {
  if (demoOn) return 'demo'
  if (err instanceof ApiError && (err.problem.status === 501 || err.problem.status === 404 || err.problem.status === 403)) return 'pending'
  return 'error'
}

/**
 * One widget = one endpoint. State is `source`: `live` (real), `demo` (synthetic, labelled), `pending` (501: "Daten folgen"),
 * `error`, `loading` (first load only). Reloads on `deps`/demo toggle and every `everyMs`; stale answers are dropped.
 */
export function useWidget<T>(o: WidgetOptions<T>) {
  const data = shallowRef<T>()
  const source = ref<Source>('loading')
  const error = ref<unknown>(null)
  let seq = 0
  let timer: ReturnType<typeof setInterval> | undefined

  async function load() {
    const mine = ++seq
    try {
      const v = await o.real()
      if (mine !== seq) return
      data.value = v
      source.value = 'live'
      error.value = null
    } catch (e) {
      if (mine !== seq) return
      error.value = e
      const s = resolveSource(e, o.demoOn.value)
      source.value = s
      data.value = s === 'demo' ? o.demo() : undefined
    }
  }
  watch(() => [o.deps(), o.demoOn.value], () => { void load() }, { immediate: true })
  if (o.everyMs) {
    timer = setInterval(() => { if (typeof document === 'undefined' || document.visibilityState !== 'hidden') void load() }, o.everyMs)
    onBeforeUnmount(() => clearInterval(timer))
  }
  return { data, source, error, reload: load }
}
export type Widget<T> = ReturnType<typeof useWidget<T>>
