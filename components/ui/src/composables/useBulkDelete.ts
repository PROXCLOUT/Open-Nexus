import { computed, ref, shallowRef } from 'vue'
import { api } from '@/api/client'
import { requestApproval, requestBatchApproval, type ApprovalAssertion } from '@/api/gate'
import { ApiError, errorMessage, unwrap } from './useApi'
import { FINISHED, type BulkOperation } from './useBulk'
import type { DeleteKind, DeleteMode } from '@/views/bulk/deleteKinds'
import type { S } from '@/api/types'

export type BulkDeletePlan = S['BulkDeletePlan']
export type DeleteItem = { type: DeleteKind; id: string }
type Sent = { data?: unknown; error?: unknown; response: Response }
export type DeleteSend = (body: Record<string, unknown>) => Promise<Sent>
export type DeleteFetch = (id: string) => Promise<BulkOperation>

export const deleteSend: DeleteSend = (body) => api.POST('/system/bulk-delete', { body: body as never })
const deleteFetch: DeleteFetch = (id) => unwrap(api.GET('/bulk/operations/{bulkId}', { params: { path: { bulkId: id } } }))

function newKey(): string {
  try { return crypto.randomUUID().replace(/-/g, '').slice(0, 32) } catch { return Math.random().toString(36).slice(2, 18) }
}

/**
 * "Auswahl löschen": plan for the whole selection (nothing happens) -> for "sofort endgültig" one signature per server batch ("Unterschrift n von m (Server X)")
 * -> one confirmation with `planHash`, `approvals` and the typed count -> parent job with a child per item. A changed world between plan and confirm
 * (`409 bulk.plan_changed`) re-plans and asks again.
 */
export function useBulkDelete(send: DeleteSend = deleteSend, fetchOp: DeleteFetch = deleteFetch) {
  const items = shallowRef<DeleteItem[]>([])
  const mode = ref<DeleteMode>('delete')
  const reason = ref('')
  const plan = shallowRef<BulkDeletePlan>()
  const operation = shallowRef<BulkOperation>()
  const phase = ref<'idle' | 'planning' | 'planned' | 'signing' | 'starting' | 'running' | 'done'>('idle')
  const error = ref('')
  const errorCode = ref('')
  /** the signature the person is on right now (batch n of m) */
  const signing = ref<{ n: number; of: number; server: string } | null>(null)
  let idempotencyKey = newKey()

  const wouldChange = computed(() => plan.value?.totals.wouldChange ?? 0)
  const batches = computed(() => plan.value?.deletion.approvals.batches ?? [])
  const nothingToDo = computed(() => !!plan.value && wouldChange.value === 0)

  function body(confirm: boolean, extra: Record<string, unknown> = {}): Record<string, unknown> {
    const b: Record<string, unknown> = { mode: mode.value, items: items.value, confirm, ...(reason.value.trim() ? { reason: reason.value.trim() } : {}) }
    if (confirm) { b.planHash = plan.value?.planHash; b.idempotencyKey = idempotencyKey }
    return { ...b, ...extra }
  }

  function fail(e: unknown) {
    error.value = errorMessage(e)
    errorCode.value = e instanceof ApiError ? e.problem.code : ''
  }

  async function makePlan(list: DeleteItem[], m: DeleteMode, why: string) {
    items.value = list
    mode.value = m
    reason.value = why
    error.value = ''
    errorCode.value = ''
    phase.value = 'planning'
    idempotencyKey = newKey()
    try {
      plan.value = (await unwrap(send(body(false)))) as BulkDeletePlan
      phase.value = 'planned'
    } catch (e) {
      fail(e)
      phase.value = 'idle'
    }
  }

  /** One signature for each batch of the plan; null when the person dismissed one (nothing has been sent then). */
  async function sign(): Promise<ApprovalAssertion[] | null> {
    const out: ApprovalAssertion[] = []
    const op = plan.value!.deletion.approvals.op
    for (const b of batches.value) {
      const step = { n: b.index, of: b.of, server: b.nodeName }
      signing.value = { n: b.index, of: b.of, server: b.nodeName }
      if (b.targets.length === 1) {
        const a = await requestApproval(op, b.targets[0]!, step)
        if (!a) return null
        out.push(a)
        continue
      }
      const batch = await requestBatchApproval(op, b.targets, step)
      if (batch === null) return null
      if (batch !== 'unsupported') { out.push(batch); continue }
      // the server cannot make one signature for these cells: one per cell
      for (const [i, target] of b.targets.entries()) {
        const a = await requestApproval(op, target, { n: i + 1, of: b.targets.length, server: b.nodeName })
        if (!a) return null
        out.push(a)
      }
    }
    return out
  }

  /** Confirms exactly the plan that was shown. Returns false if nothing was started. */
  async function confirm(confirmCount?: number): Promise<boolean> {
    if (!plan.value) return false
    error.value = ''
    let approvals: ApprovalAssertion[] | undefined
    if (mode.value === 'purge_now' && batches.value.length) {
      phase.value = 'signing'
      try { approvals = (await sign()) ?? undefined } catch (e) { fail(e); phase.value = 'planned'; return false } finally { signing.value = null }
      if (!approvals) { phase.value = 'planned'; return false } // dismissed: nothing happens
    }
    phase.value = 'starting'
    try {
      const extra = { ...(mode.value === 'purge_now' ? { confirmCount: confirmCount ?? wouldChange.value } : {}), ...(approvals ? { approvals } : {}) }
      const job = (await unwrap(send(body(true, extra)))) as { id: string }
      operation.value = await fetchOp(job.id)
      phase.value = FINISHED.includes(operation.value.status) ? 'done' : 'running'
      return true
    } catch (e) {
      if (e instanceof ApiError && e.problem.code === 'bulk.plan_changed') {
        await makePlan(items.value, mode.value, reason.value)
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

  /** Failed items again (normal deletion only: a signature is used up once). */
  async function retryFailed() {
    if (!operation.value) return
    try {
      const job = await unwrap(api.POST('/bulk/operations/{bulkId}/retry-failed', { params: { path: { bulkId: operation.value.id } } }))
      operation.value = await fetchOp((job as { id: string }).id)
      phase.value = 'running'
    } catch (e) { fail(e) }
  }

  return { items, mode, plan, operation, phase, error, errorCode, signing, wouldChange, batches, nothingToDo, failedCount: computed(() => operation.value?.totals.failed ?? 0), makePlan, confirm, refresh, retryFailed }
}
