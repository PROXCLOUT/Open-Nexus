import { describe, expect, it, vi } from 'vitest'
import { usePlanConfirm } from '../composables/usePlanConfirm'
import type { Plan } from '../api/types'

const plan: Plan = { action: 'service.delete', steps: [{ key: 'plan.backup_before' }, { key: 'plan.delete_service', params: { name: 'shop' } }], destructive: true }
const job = { id: '01JOB', type: 'service.delete', status: 'queued', createdAt: '2026-11-23T08:00:00Z' }

function response(status: number, data?: unknown, error?: unknown) {
  return { data, error, response: new Response(null, { status }) }
}

describe('PlanConfirm behaviour (usePlanConfirm)', () => {
  it('asks for the plan with confirm=false and executes nothing yet', async () => {
    const request = vi.fn(async (confirm: boolean) => (confirm ? response(202, job) : response(200, plan)))
    const c = usePlanConfirm(request)
    await c.load()
    expect(request).toHaveBeenCalledTimes(1)
    expect(request).toHaveBeenCalledWith(false)
    expect(c.plan.value).toEqual(plan)
    expect(c.jobId.value).toBe('')
  })

  it('executes only after confirm() and then tracks the job', async () => {
    const request = vi.fn(async (confirm: boolean) => (confirm ? response(202, job) : response(200, plan)))
    const c = usePlanConfirm(request)
    await c.load()
    await c.confirm()
    expect(request).toHaveBeenNthCalledWith(2, true)
    expect(c.jobId.value).toBe('01JOB')
    c.onJobDone({ ...job, status: 'succeeded' })
    expect(c.finished.value?.status).toBe('succeeded')
  })

  it('confirms at most once', async () => {
    const request = vi.fn(async (confirm: boolean) => (confirm ? response(202, job) : response(200, plan)))
    const c = usePlanConfirm(request)
    await c.load()
    await c.confirm()
    await c.confirm()
    expect(request.mock.calls.filter(([x]) => x === true)).toHaveLength(1)
  })

  it('does not execute when there is no plan (plan request failed)', async () => {
    const request = vi.fn(async () => response(403, undefined, { code: 'auth.forbidden', title: 'Forbidden', status: 403 }))
    const c = usePlanConfirm(request)
    await c.load()
    expect(c.plan.value).toBeUndefined()
    expect(c.error.value).not.toBe('')
    await c.confirm()
    expect(request).toHaveBeenCalledTimes(1)
  })

  it('keeps the plan and shows the error when the confirmed call fails', async () => {
    const request = vi.fn(async (confirm: boolean) => (confirm ? response(409, undefined, { code: 'service.not_found', title: 'Gone', status: 409 }) : response(200, plan)))
    const c = usePlanConfirm(request)
    await c.load()
    await c.confirm()
    expect(c.plan.value).toEqual(plan)
    expect(c.jobId.value).toBe('')
    expect(c.error.value).not.toBe('')
  })

  it('assistant proposals bring their own plan: no dry call, execution still needs confirm', async () => {
    const request = vi.fn(async () => response(202, job))
    const c = usePlanConfirm(request, plan)
    await c.load()
    expect(request).not.toHaveBeenCalled()
    expect(c.plan.value).toEqual(plan)
    await c.confirm()
    expect(request).toHaveBeenCalledTimes(1)
    expect(request).toHaveBeenCalledWith(true)
  })
})
