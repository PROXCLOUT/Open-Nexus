import { createSSRApp, h, ref } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const requestApproval = vi.fn()
const requestBatchApproval = vi.fn()
vi.mock('../api/gate', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../api/gate')>()),
  requestApproval: (op: string, target: unknown, step?: unknown) => requestApproval(op, target, step),
  requestBatchApproval: (op: string, targets: unknown, step?: unknown) => requestBatchApproval(op, targets, step),
}))
vi.mock('../api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('../api/client')>()), api: { POST: vi.fn(), GET: vi.fn() } }))

import { i18n, setLocale } from '../i18n'
import { useBulkDelete, type BulkDeletePlan, type DeleteSend } from '../composables/useBulkDelete'
import { useSelection } from '../composables/useSelection'
import { DELETE_CAPABILITY, canBulkDelete, canBulkPurgeNow } from '../views/bulk/deleteKinds'
import BulkDeleteDialog from '../components/domain/BulkDeleteDialog.vue'
import PlanSteps from '../components/domain/PlanSteps.vue'

const ok = (data: unknown) => ({ data, response: { ok: true, status: 200, statusText: '' } as Response })
const problem = (status: number, code: string) => ({ error: { status, title: code, code }, response: { ok: false, status, statusText: '' } as Response })
const target = (id: string) => ({ type: 'environment' as const, id })

const plan = (hash = 'h1', batches: BulkDeletePlan['deletion']['approvals']['batches'] = []): BulkDeletePlan => ({
  action: 'bulk.deletions.purge_now', steps: [{ key: 'plan.bulk_delete_purge_now', params: { items: 3, cells: 4, services: 5, databases: 1, domains: 2, backups: 6, skipped: 1, forbidden: 0 } }, { key: 'plan.purge_now_irreversible', params: {} }],
  destructive: true, resource: 'deletions', planHash: hash, maxBatch: 200,
  totals: { total: 4, wouldChange: 3, skipped: 1, forbidden: 0 },
  items: [
    { id: 'project:p1', name: 'Alpha', outcome: 'would_change' },
    { id: 'project:p2', name: 'Beta', outcome: 'would_change' },
    { id: 'environment:e9', name: 'demo / production', outcome: 'skipped', reason: { code: 'environment.production_protected' } },
  ],
  deletion: { mode: 'purge_now', totals: { items: 3, cells: 4, services: 5, databases: 1, domains: 2, backups: 6 }, approvals: { op: 'cell.purge_now', batches } },
} as unknown as BulkDeletePlan)

const batches = [
  { index: 1, of: 2, nodeId: 'n1', nodeName: 'alpha', cells: ['c-a', 'c-b', 'c-c'], targets: [target('a'), target('b'), target('c')] },
  { index: 2, of: 2, nodeId: 'n2', nodeName: 'beta', cells: ['c-d'], targets: [target('d')] },
]
const items = [{ type: 'project' as const, id: 'p1' }, { type: 'project' as const, id: 'p2' }]
const operation = { id: 'op1', resource: 'deletions', action: 'purge_now', status: 'running', onError: 'continue', createdAt: '2026-11-29T00:00:00Z', totals: { total: 2, queued: 0, running: 2, succeeded: 0, failed: 0, skipped: 0, canceled: 0 } }

describe('multi-selection of the lists', () => {
  it('keeps what was ticked across pages and hands the explicit ids to the delete flow', () => {
    const rows = ref([{ id: 'a' }, { id: 'b' }])
    const sel = useSelection((r: { id: string }) => r.id, rows, ref(10))
    sel.toggle(rows.value[0]!)
    rows.value = [{ id: 'c' }]
    sel.toggle(rows.value[0]!)
    expect([...sel.picked.value]).toEqual(['a', 'c'])
    expect(sel.target().ids).toEqual(['a', 'c'])
  })

  it('offers deleting by the capability of the single action; "sofort endgültig" only with system.purge', () => {
    const can = (...caps: string[]) => caps.every((c) => ['project.delete', 'service.manage'].includes(c))
    expect(canBulkDelete('project', can)).toBe(true)
    expect(canBulkDelete('subscription', can)).toBe(false)
    expect(canBulkPurgeNow(can)).toBe(false)
    expect(canBulkPurgeNow((c) => c === 'system.purge')).toBe(true)
    expect(Object.keys(DELETE_CAPABILITY).sort()).toEqual(['customer', 'environment', 'project', 'service', 'subscription'])
  })
})

describe('bulk delete flow', () => {
  beforeEach(() => { requestApproval.mockReset(); requestBatchApproval.mockReset() })

  it('plans the whole selection with ONE request and sends nothing destructive', async () => {
    const send = vi.fn<DeleteSend>(async () => ok(plan()))
    const flow = useBulkDelete(send, async () => operation as never)
    await flow.makePlan(items, 'purge_now', 'Vertrag beendet')
    expect(send).toHaveBeenCalledTimes(1)
    expect(send.mock.calls[0]![0]).toEqual({ mode: 'purge_now', items, confirm: false, reason: 'Vertrag beendet' })
    expect(flow.phase.value).toBe('planned')
    expect(flow.wouldChange.value).toBe(3)
    expect(requestApproval).not.toHaveBeenCalled()
  })

  it('"Unterschrift n von m (Server X)": one signature per server batch, a single cell asks as a single signature; then ONE confirm with all of them', async () => {
    requestBatchApproval.mockResolvedValueOnce({ optionsId: 'b1' })
    requestApproval.mockResolvedValueOnce({ optionsId: 'b2' })
    const send = vi.fn<DeleteSend>(async (b) => (b.confirm ? ok({ id: 'op1' }) : ok(plan('h1', batches))))
    const flow = useBulkDelete(send, async () => operation as never)
    await flow.makePlan(items, 'purge_now', 'Vertrag beendet')
    expect(await flow.confirm(3)).toBe(true)
    expect(requestBatchApproval).toHaveBeenCalledWith('cell.purge_now', batches[0]!.targets, { n: 1, of: 2, server: 'alpha' })
    expect(requestApproval).toHaveBeenCalledWith('cell.purge_now', target('d'), { n: 2, of: 2, server: 'beta' })
    expect(send).toHaveBeenCalledTimes(2)
    const body = send.mock.calls[1]![0]
    expect(body).toMatchObject({ mode: 'purge_now', confirm: true, planHash: 'h1', confirmCount: 3, reason: 'Vertrag beendet', approvals: [{ optionsId: 'b1' }, { optionsId: 'b2' }] })
    expect(String(body.idempotencyKey).length).toBeGreaterThan(8)
    expect(flow.phase.value).toBe('running')
  })

  it('a dismissed signature sends nothing and stays on the plan', async () => {
    requestBatchApproval.mockResolvedValueOnce({ optionsId: 'b1' })
    requestApproval.mockResolvedValueOnce(null)
    const send = vi.fn<DeleteSend>(async (b) => (b.confirm ? ok({ id: 'op1' }) : ok(plan('h1', batches))))
    const flow = useBulkDelete(send, async () => operation as never)
    await flow.makePlan(items, 'purge_now', 'Grund')
    expect(await flow.confirm(3)).toBe(false)
    expect(send).toHaveBeenCalledTimes(1)
    expect(flow.phase.value).toBe('planned')
  })

  it('normal deletion needs no signature and no typed count', async () => {
    const send = vi.fn<DeleteSend>(async (b) => (b.confirm ? ok({ id: 'op1' }) : ok({ ...plan('h2'), deletion: { ...plan().deletion, mode: 'delete' } })))
    const flow = useBulkDelete(send, async () => ({ ...operation, status: 'succeeded' }) as never)
    await flow.makePlan(items, 'delete', 'Aufräumen')
    expect(await flow.confirm()).toBe(true)
    expect(requestApproval).not.toHaveBeenCalled()
    expect(send.mock.calls[1]![0]).not.toHaveProperty('confirmCount')
    expect(send.mock.calls[1]![0]).not.toHaveProperty('approvals')
    expect(flow.phase.value).toBe('done')
  })

  it('409 bulk.plan_changed shows the new plan and starts nothing', async () => {
    let n = 0
    const send = vi.fn<DeleteSend>(async (b) => (b.confirm ? problem(409, 'bulk.plan_changed') : ok(plan(`h${++n}`))))
    const flow = useBulkDelete(send, async () => operation as never)
    await flow.makePlan(items, 'delete', '')
    expect(await flow.confirm()).toBe(false)
    expect(flow.errorCode.value).toBe('bulk.plan_changed')
    expect(flow.plan.value?.planHash).toBe('h2')
    expect(flow.phase.value).toBe('planned')
  })
})

describe('dialog texts', () => {
  beforeAll(async () => { await setLocale('de') })
  const render = (component: unknown, props: Record<string, unknown>) => renderToString(createSSRApp({ render: () => h(component as never, props) }).use(i18n))

  for (const [lang, title, warn] of [
    ['de', '2 Einträge sofort endgültig löschen', 'unwiderruflich'],
    ['en', 'Permanently delete 2 entries now', 'irreversibly'],
    ['fr', 'Supprimer définitivement 2 entrées maintenant', 'irréversible'],
    ['es', 'Eliminar definitivamente 2 entradas ahora', 'irreversible'],
  ] as const) {
    it(`purge dialog (${lang}) names the count and the irreversible effect`, async () => {
      await setLocale(lang)
      const html = await render(BulkDeleteDialog, { items, mode: 'purge_now' })
      expect(html).toContain(title)
      expect(html).toContain(warn)
      expect(html).not.toContain('bulkdelete.')
    })

    it(`plan steps (${lang}) are translated, not raw keys`, async () => {
      await setLocale(lang)
      const p = plan('h', batches)
      const html = await render(PlanSteps, { plan: { action: p.action, steps: [...p.steps, { key: 'plan.bulk_delete_signatures', params: { signatures: 2, servers: 2, cells: 4 } }, { key: 'plan.bulk_delete_each_checked', params: { mode: 'purge_now' } }], destructive: true } })
      expect(html).not.toContain('plan.bulk_delete')
      expect(html).toContain('64')
    })
  }
})
