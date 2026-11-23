import { computed, ref, shallowRef } from 'vue'
import { api } from '@/api/client'
import { ApiError, errorMessage, unwrap } from './useApi'
import type { S } from '@/api/types'

export type BulkResource = 'subscriptions' | 'services' | 'domains' | 'customers'
export type BulkPlan = S['BulkPlan']
export type BulkOperation = S['BulkOperation']
export type BulkOnError = 'continue' | 'stop'

export interface BulkSpec {
  resource: BulkResource
  action: string
  params?: Record<string, unknown>
  ids?: string[]
  filter?: Record<string, unknown>
  onError?: BulkOnError
  concurrency?: number
}

type Sent = { data?: unknown; error?: unknown; response: Response }
/** Sends one bulk request body; replaceable in tests. */
export type BulkSend = (resource: BulkResource, body: Record<string, unknown>) => Promise<Sent>
export type BulkFetch = (id: string) => Promise<BulkOperation>

export const bulkSend: BulkSend = (resource, body) => {
  const b = body as never
  switch (resource) {
    case 'subscriptions': return api.POST('/bulk/subscriptions', { body: b })
    case 'services': return api.POST('/bulk/services', { body: b })
    case 'domains': return api.POST('/bulk/domains', { body: b })
    case 'customers': return api.POST('/bulk/customers', { body: b })
  }
}

const bulkFetch: BulkFetch = (id) => unwrap(api.GET('/bulk/operations/{bulkId}', { params: { path: { bulkId: id } } }))

export const FINISHED = ['succeeded', 'partial', 'failed', 'canceled']

function newKey(): string {
  try { return crypto.randomUUID().replace(/-/g, '').slice(0, 32) } catch { return Math.random().toString(36).slice(2, 18) }
}

/**
 * The bulk flow: plan (nothing happens) -> confirm with `planHash` -> parent job progress.
 * A changed world between plan and confirm (`409 bulk.plan_changed`) re-plans and asks for a new confirmation.
 */
export function useBulkFlow(send: BulkSend = bulkSend, fetchOp: BulkFetch = bulkFetch) {
  const spec = shallowRef<BulkSpec>()
  const plan = shallowRef<BulkPlan>()
  const operation = shallowRef<BulkOperation>()
  const phase = ref<'idle' | 'planning' | 'planned' | 'starting' | 'running' | 'done'>('idle')
  const error = ref('')
  const errorCode = ref('')
  const replanned = ref(false)
  let idempotencyKey = newKey()

  function body(s: BulkSpec, confirm: boolean): Record<string, unknown> {
    const b: Record<string, unknown> = { action: s.action, confirm, onError: s.onError ?? 'continue', concurrency: s.concurrency ?? 5 }
    if (s.params && Object.keys(s.params).length) b.params = s.params
    if (s.ids) b.ids = s.ids
    else b.filter = s.filter ?? {}
    if (confirm) { b.planHash = plan.value?.planHash; b.idempotencyKey = idempotencyKey }
    return b
  }

  function fail(e: unknown) {
    error.value = errorMessage(e)
    errorCode.value = e instanceof ApiError ? e.problem.code : ''
  }

  async function makePlan(s: BulkSpec) {
    spec.value = s
    error.value = ''
    errorCode.value = ''
    phase.value = 'planning'
    idempotencyKey = newKey()
    try {
      plan.value = (await unwrap(send(s.resource, body(s, false)))) as BulkPlan
      phase.value = 'planned'
    } catch (e) {
      fail(e)
      phase.value = 'idle'
    }
  }

  /** Confirms exactly the plan that was shown (bound by `planHash`). Returns false if nothing was started. */
  async function confirm(): Promise<boolean> {
    const s = spec.value
    if (!s || !plan.value) return false
    phase.value = 'starting'
    error.value = ''
    try {
      const job = (await unwrap(send(s.resource, body(s, true)))) as { id: string }
      operation.value = await fetchOp(job.id)
      phase.value = FINISHED.includes(operation.value.status) ? 'done' : 'running'
      return true
    } catch (e) {
      if (e instanceof ApiError && e.problem.code === 'bulk.plan_changed') {
        // The selection or its state changed since the plan was shown: show the new plan, ask again.
        replanned.value = true
        await makePlan(s)
        error.value = errorMessage(e)
        errorCode.value = 'bulk.plan_changed'
        return false
      }
      fail(e)
      phase.value = 'planned'
      return false
    }
  }

  async function refresh() {
    if (!operation.value) return
    try {
      operation.value = await fetchOp(operation.value.id)
      if (FINISHED.includes(operation.value.status)) phase.value = 'done'
    } catch (e) { fail(e) }
  }

  async function retryFailed() {
    if (!operation.value) return
    try {
      const job = await unwrap(api.POST('/bulk/operations/{bulkId}/retry-failed', { params: { path: { bulkId: operation.value.id } } }))
      operation.value = await fetchOp((job as { id: string }).id)
      phase.value = 'running'
    } catch (e) { fail(e) }
  }

  async function cancel() {
    if (!operation.value) return
    try {
      await unwrap(api.POST('/bulk/operations/{bulkId}/cancel', { params: { path: { bulkId: operation.value.id } } }))
      await refresh()
    } catch (e) { fail(e) }
  }

  const totals = computed(() => plan.value?.totals)
  const nothingToDo = computed(() => !!plan.value && plan.value.totals.wouldChange === 0)
  const failedCount = computed(() => operation.value?.totals.failed ?? 0)

  return { spec, plan, operation, phase, error, errorCode, replanned, totals, nothingToDo, failedCount, makePlan, confirm, refresh, retryFailed, cancel }
}
