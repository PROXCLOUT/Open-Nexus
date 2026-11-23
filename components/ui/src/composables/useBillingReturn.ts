import { getCurrentInstance, onUnmounted, ref, shallowRef } from 'vue'
import type { S } from '@/api/types'

export type CustomerBilling = S['CustomerBilling']
export type ReturnState = 'checking' | 'confirmed' | 'expired' | 'slow' | 'error'

export interface BillingReturnDeps {
  /** `GET /customers/{id}/billing` */
  load: () => Promise<CustomerBilling>
  /** `POST /customers/{id}/billing/refresh`: active reconciliation with the provider */
  refresh: () => Promise<CustomerBilling>
  intervalMs?: number
  /** After this many polls without confirmation the page says it takes longer than usual (still no assumption). */
  slowAfter?: number
}

/**
 * What the page after the hosted payment page may say, derived ONLY from the polled billing status.
 * The redirect itself (query parameters such as `?success=1` or `session_id`) is never evidence and is not read here:
 * the status must come from a verified webhook or reconciliation (`lastVerifiedBy`).
 */
export function evaluateReturn(b: CustomerBilling): Exclude<ReturnState, 'slow' | 'error'> {
  if (b.pendingCheckout?.status === 'expired') return 'expired'
  const waiting = b.pendingCheckout && (b.pendingCheckout.status === 'open' || b.pendingCheckout.status === 'awaiting_confirmation')
  const paid = b.subscriptions.some((s) => (s.status === 'active' || s.status === 'trial') && !!s.lastVerifiedBy)
  return paid && !waiting ? 'confirmed' : 'checking'
}

export function useBillingReturn(deps: BillingReturnDeps) {
  const state = ref<ReturnState>('checking')
  const billing = shallowRef<CustomerBilling>()
  const polls = ref(0)
  let timer: ReturnType<typeof setTimeout> | undefined
  let stopped = false

  async function tick() {
    if (stopped) return
    polls.value++
    try {
      // Every second poll asks the provider actively (reconciliation); the others read the stored, verified status.
      billing.value = polls.value % 2 === 1 ? await deps.refresh() : await deps.load()
      const next = evaluateReturn(billing.value)
      if (next !== 'checking') { state.value = next; return }
      state.value = polls.value >= (deps.slowAfter ?? 10) ? 'slow' : 'checking'
    } catch {
      state.value = 'error'
    }
    if (!stopped) timer = setTimeout(tick, deps.intervalMs ?? 3000)
  }

  function start() { stopped = false; void tick() }
  function stop() { stopped = true; clearTimeout(timer) }
  if (getCurrentInstance()) onUnmounted(stop)
  return { state, billing, polls, start, stop }
}
