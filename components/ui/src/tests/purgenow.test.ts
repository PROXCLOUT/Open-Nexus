import { beforeEach, describe, expect, it, vi } from 'vitest'

const requestApproval = vi.fn()
const requestBatchApproval = vi.fn()
vi.mock('../api/gate', () => ({
  requestApproval: (op: string, target: unknown, step?: unknown) => (step === undefined ? requestApproval(op, target) : requestApproval(op, target, step)),
  requestBatchApproval: (op: string, targets: unknown) => requestBatchApproval(op, targets),
}))

const post = vi.fn()
const get = vi.fn()
vi.mock('../api/client', () => ({ api: { POST: (...a: unknown[]) => post(...a), GET: (...a: unknown[]) => get(...a) } }))

import { usePlanConfirm } from '../composables/usePlanConfirm'
import { purgeNowApproval, purgeNowRequest, type PurgeNowSpec } from '../composables/usePurgeNow'
import type { Plan } from '../api/types'

const plan = (second: string): Plan => ({ action: 'project.purge_now', steps: [{ key: 'plan.purge_now_project' }, { key: second }], destructive: true })
const job = { id: '01JOB', type: 'project.purge_now', status: 'queued', createdAt: '2026-11-27T08:00:00Z' }
const ok = (status: number, data: unknown) => ({ data, response: new Response(null, { status }) })

describe('"Endgültig löschen" (system.purge)', () => {
  beforeEach(() => { vi.clearAllMocks(); requestBatchApproval.mockReset(); requestApproval.mockReset() })

  const cells = [{ type: 'environment' as const, id: 'e1' }, { type: 'environment' as const, id: 'e2' }, { type: 'environment' as const, id: 'e3' }]
  const projectSpec = { op: 'cell.purge_now', target: { type: 'project' as const, id: 'p1' }, targets: async () => cells }

  it('several cells: ONE signature for all of them, sent as the only entry of `approvals`', async () => {
    requestBatchApproval.mockResolvedValueOnce({ optionsId: 'batch-1' })
    const request = vi.fn(async (confirm: boolean) => (confirm ? ok(202, job) : ok(200, plan('plan.purge_now_second_signature_per_cell'))))
    const c = usePlanConfirm(request, undefined, projectSpec)
    await c.load()
    await c.confirm()
    expect(requestBatchApproval).toHaveBeenCalledTimes(1)
    expect(requestBatchApproval).toHaveBeenCalledWith('cell.purge_now', cells)
    expect(requestApproval).not.toHaveBeenCalled() // no second, third prompt
    expect(request).toHaveBeenLastCalledWith(true, undefined, [{ optionsId: 'batch-1' }])
    expect(c.jobId.value).toBe('01JOB')
  })

  it('nothing is sent when the one signature is dismissed', async () => {
    requestBatchApproval.mockResolvedValueOnce(null)
    const request = vi.fn(async (confirm: boolean) => (confirm ? ok(202, job) : ok(200, plan('plan.purge_now_second_signature_per_cell'))))
    const c = usePlanConfirm(request, undefined, projectSpec)
    await c.load()
    await c.confirm()
    expect(request).toHaveBeenCalledTimes(1) // only the plan
    expect(requestApproval).not.toHaveBeenCalled()
  })

  it('signs the own operation once per cell (fallback: cells on several servers or approval page) and sends the assertions in `approvals`', async () => {
    requestBatchApproval.mockResolvedValueOnce('unsupported')
    requestApproval.mockImplementation(async (_op: string, target: { id: string }) => ({ optionsId: `o-${target.id}` }))
    const request = vi.fn(async (confirm: boolean) => (confirm ? ok(202, job) : ok(200, plan('plan.purge_now_second_signature_per_cell'))))
    const spec = { op: 'cell.purge_now', target: { type: 'project' as const, id: 'p1' }, targets: async () => [{ type: 'environment' as const, id: 'e1' }, { type: 'environment' as const, id: 'e2' }] }
    const c = usePlanConfirm(request, undefined, spec)
    await c.load()
    await c.confirm()
    expect(requestApproval.mock.calls).toEqual([['cell.purge_now', { type: 'environment', id: 'e1' }, { n: 1, of: 2 }], ['cell.purge_now', { type: 'environment', id: 'e2' }, { n: 2, of: 2 }]])
    expect(request).toHaveBeenLastCalledWith(true, undefined, [{ optionsId: 'o-e1' }, { optionsId: 'o-e2' }])
    expect(c.jobId.value).toBe('01JOB')
  })

  it('a single cell needs one assertion in `approval`; nothing is sent when the signature is dismissed', async () => {
    requestApproval.mockResolvedValueOnce(null)
    const request = vi.fn(async (confirm: boolean) => (confirm ? ok(202, job) : ok(200, plan('plan.purge_now_second_signature'))))
    const c = usePlanConfirm(request, undefined, purgeNowApproval({ kind: 'environment', id: 'e1', name: 'Staging' }))
    await c.load()
    await c.confirm()
    expect(request).toHaveBeenCalledTimes(1) // only the plan: dismissed means nothing happens
    requestApproval.mockResolvedValueOnce({ optionsId: 'x' })
    await c.confirm()
    expect(requestApproval).toHaveBeenLastCalledWith('cell.purge_now', { type: 'environment', id: 'e1' })
    expect(request).toHaveBeenLastCalledWith(true, { optionsId: 'x' }, undefined)
  })

  it('an external mail server needs no signature: the plan has no signature step', async () => {
    const request = vi.fn(async (confirm: boolean) => (confirm ? ok(202, job) : ok(200, plan('plan.purge_now_no_cell'))))
    const c = usePlanConfirm(request, undefined, purgeNowApproval({ kind: 'mailDomain', id: 'd1', name: 'alpha.example' }))
    await c.load()
    await c.confirm()
    expect(requestApproval).not.toHaveBeenCalled()
    expect(request).toHaveBeenLastCalledWith(true)
  })

  it('every kind uses its own approval operation and its own endpoint with reason and typed name', async () => {
    post.mockResolvedValue(ok(200, plan('plan.purge_now_irreversible')))
    const specs: Array<[PurgeNowSpec, string, string]> = [
      [{ kind: 'environment', id: 'e1', name: 'Staging' }, '/environments/{environmentId}/purge-now', 'cell.purge_now'],
      [{ kind: 'project', id: 'p1', name: 'Shop' }, '/projects/{projectId}/purge-now', 'cell.purge_now'],
      [{ kind: 'subscription', id: 's1', name: 'Abo' }, '/subscriptions/{subscriptionId}/purge-now', 'cell.purge_now'],
      [{ kind: 'mailDomain', id: 'd1', name: 'alpha.example' }, '/mail/domains/{mailDomainId}/purge-now', 'mail.purge_now'],
      [{ kind: 'mailbox', id: 'm1', mailDomainId: 'd1', name: 'info@alpha.example' }, '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/purge-now', 'mail.purge_now'],
    ]
    for (const [spec, path, op] of specs) {
      post.mockClear()
      await purgeNowRequest(spec, { reason: 'Vertrag beendet', confirmName: spec.name })(false)
      expect(post.mock.calls[0]![0]).toBe(path)
      expect(post.mock.calls[0]![1].body).toEqual({ confirm: false, reason: 'Vertrag beendet', confirmName: spec.name })
      expect(purgeNowApproval(spec).op).toBe(op)
      expect(purgeNowApproval(spec).op).not.toBe('cell.purge') // the signature of the normal purge never counts
    }
  })

  it('without a reason (policy: optional) no `reason` is sent at all, the server would refuse an empty one', async () => {
    post.mockResolvedValue(ok(200, plan('plan.purge_now_irreversible')))
    await purgeNowRequest({ kind: 'project', id: 'p1', name: 'Shop' }, { reason: '', confirmName: 'Shop' })(true)
    expect(post.mock.calls[0]![1].body).toEqual({ confirm: true, confirmName: 'Shop' })
  })

  it('the signatures of a subscription are one per environment of all its projects', async () => {
    get.mockImplementation(async (path: string, opts: { params: { path: Record<string, string> } }) => {
      if (path === '/subscriptions/{subscriptionId}/projects') return ok(200, { items: [{ id: 'p1' }, { id: 'p2' }] })
      return ok(200, { items: opts.params.path.projectId === 'p1' ? [{ id: 'e1' }, { id: 'e2' }] : [{ id: 'e3' }] })
    })
    const targets = await purgeNowApproval({ kind: 'subscription', id: 's1', name: 'Abo' }).targets!()
    expect(targets.map((t) => t.id)).toEqual(['e1', 'e2', 'e3'])
  })
})
