import { describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { useBulkFlow, type BulkOperation, type BulkPlan, type BulkSend } from '../composables/useBulk'
import { useSelection, BULK_MAX } from '../composables/useSelection'
import { availableActions, buildParams, paramsComplete, BULK_ACTIONS } from '../views/bulk/actions'

const ok = (data: unknown) => ({ data, response: { ok: true, status: 200, statusText: '' } as Response })
const problem = (status: number, code: string) => ({ error: { status, title: code, code }, response: { ok: false, status, statusText: '' } as Response })

const plan = (hash: string): BulkPlan => ({
  action: 'bulk.subscription.suspend', steps: [], resource: 'subscriptions', planHash: hash, maxBatch: 200,
  totals: { total: 3, wouldChange: 1, skipped: 1, forbidden: 1 },
  items: [
    { id: 'a', name: 'A', outcome: 'would_change' },
    { id: 'b', name: 'B', outcome: 'skipped', reason: { code: 'subscription.suspended' } },
    { id: 'c', name: 'C', outcome: 'forbidden', reason: { code: 'auth.forbidden' } },
  ],
})
const operation = (status: BulkOperation['status']): BulkOperation => ({
  id: 'bulk1', resource: 'subscriptions', action: 'suspend', status, onError: 'continue', createdAt: '2026-01-01T00:00:00Z',
  totals: { total: 1, queued: 0, running: 0, succeeded: status === 'succeeded' ? 1 : 0, failed: 0, skipped: 0, canceled: 0 },
})

describe('bulk flow: plan, confirm with planHash, job', () => {
  it('plans without confirm and sends nothing else', async () => {
    const send = vi.fn<BulkSend>(async () => ok(plan('h1')))
    const flow = useBulkFlow(send, async () => operation('running'))
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', ids: ['a', 'b', 'c'] })
    expect(send).toHaveBeenCalledTimes(1)
    const body = send.mock.calls[0][1]
    expect(body.confirm).toBe(false)
    expect(body.planHash).toBeUndefined()
    expect(body.ids).toEqual(['a', 'b', 'c'])
    expect(flow.phase.value).toBe('planned')
    expect(flow.totals.value?.wouldChange).toBe(1)
  })

  it('confirms exactly the shown plan: planHash and idempotency key are sent', async () => {
    const send = vi.fn<BulkSend>(async (_r, b) => (b.confirm ? ok({ id: 'bulk1' }) : ok(plan('h1'))))
    const flow = useBulkFlow(send, async () => operation('running'))
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', ids: ['a'] })
    expect(await flow.confirm()).toBe(true)
    const confirmBody = send.mock.calls[1][1]
    expect(confirmBody.confirm).toBe(true)
    expect(confirmBody.planHash).toBe('h1')
    expect(String(confirmBody.idempotencyKey).length).toBeGreaterThan(8)
    expect(flow.phase.value).toBe('running')
    expect(flow.operation.value?.id).toBe('bulk1')
  })

  it('409 bulk.plan_changed re-plans, shows the new plan and does not start anything', async () => {
    let n = 0
    const send = vi.fn<BulkSend>(async (_r, b) => {
      if (b.confirm) return problem(409, 'bulk.plan_changed')
      return ok(plan(`h${++n}`))
    })
    const flow = useBulkFlow(send, async () => operation('running'))
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', ids: ['a'] })
    expect(await flow.confirm()).toBe(false)
    expect(flow.replanned.value).toBe(true)
    expect(flow.errorCode.value).toBe('bulk.plan_changed')
    expect(flow.plan.value?.planHash).toBe('h2')
    expect(flow.operation.value).toBeUndefined()
    expect(flow.phase.value).toBe('planned')
  })

  it('a new plan gets a new idempotency key, a repeated confirm of the same plan keeps it', async () => {
    const send = vi.fn<BulkSend>(async (_r, b) => (b.confirm ? ok({ id: 'bulk1' }) : ok(plan('h1'))))
    const flow = useBulkFlow(send, async () => operation('succeeded'))
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', ids: ['a'] })
    await flow.confirm()
    const first = send.mock.calls[1][1].idempotencyKey
    await flow.confirm()
    expect(send.mock.calls[2][1].idempotencyKey).toBe(first)
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', ids: ['a'] })
    await flow.confirm()
    expect(send.mock.calls[4][1].idempotencyKey).not.toBe(first)
  })

  it('nothing to do blocks the confirm button state', async () => {
    const empty = { ...plan('h'), totals: { total: 1, wouldChange: 0, skipped: 1, forbidden: 0 } }
    const flow = useBulkFlow(async () => ok(empty), async () => operation('running'))
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', ids: ['a'] })
    expect(flow.nothingToDo.value).toBe(true)
  })

  it('uses the filter instead of ids for "alle passenden Filter"', async () => {
    const send = vi.fn<BulkSend>(async () => ok(plan('h')))
    const flow = useBulkFlow(send, async () => operation('running'))
    await flow.makePlan({ resource: 'subscriptions', action: 'suspend', filter: { status: 'active' } })
    expect(send.mock.calls[0][1].filter).toEqual({ status: 'active' })
    expect(send.mock.calls[0][1].ids).toBeUndefined()
  })
})

describe('selection', () => {
  const rows = ref([{ id: 'a' }, { id: 'b' }, { id: 'c' }])
  const sel = () => useSelection((r: { id: string }) => r.id, rows, ref(450))

  it('selects page-wise and offers all matching', () => {
    const s = sel()
    s.togglePage()
    expect(s.count.value).toBe(3)
    expect(s.canSelectAllMatching.value).toBe(true)
    expect(s.target().ids).toEqual(['a', 'b', 'c'])
  })

  it('all matching switches to filter mode and flags more than the maximum', () => {
    const s = sel()
    s.togglePage()
    s.selectAllMatching()
    expect(s.count.value).toBe(450)
    expect(s.tooMany.value).toBe(450 > BULK_MAX)
    expect(s.target({ status: 'active', q: '' })).toEqual({ filter: { status: 'active' } })
    s.toggle(rows.value[0])
    expect(s.allMatching.value).toBe(false)
    expect(s.count.value).toBe(2)
  })
})

describe('action table', () => {
  it('only offers actions the user could hold', () => {
    const can = (...caps: string[]) => caps.some((c) => ['service.control'].includes(c))
    expect(availableActions('services', can).map((a) => a.id)).toEqual(['start', 'stop', 'restart'])
    expect(availableActions('subscriptions', () => false)).toEqual([])
  })

  it('builds params and knows when they are complete', () => {
    const def = BULK_ACTIONS.subscriptions.find((a) => a.id === 'set_update_policy')!
    expect(paramsComplete(def, {})).toBe(false)
    expect(buildParams(def, { policy: 'security_only' })).toEqual({ policy: { auto: 'security_only' } })
    const plan = BULK_ACTIONS.subscriptions.find((a) => a.id === 'change_plan')!
    expect(buildParams(plan, { planId: 'p1' })).toEqual({ planId: 'p1' })
  })

  it('offers only actions the control plane carries out', () => {
    const ids = (r: keyof typeof BULK_ACTIONS) => BULK_ACTIONS[r].map((a) => a.id)
    expect(ids('subscriptions')).toEqual(['change_plan', 'suspend', 'resume', 'set_limit_overrides', 'set_update_policy'])
    expect(ids('customers')).toEqual(['suspend', 'resume'])
    expect(ids('domains')).toEqual(['verify'])
    expect(ids('services')).toContain('update_software')
  })
})
