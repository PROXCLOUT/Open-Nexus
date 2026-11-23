// Playwright mocks and shot list for bulk actions (Phase 3). Screenshot script only, never app code.
// Usage in the runner: import { install, shots } from './p3/bulk.mjs'; await install(page); for (const s of shots) { await page.goto(base + s.path); await s.before?.(page); screenshot }
const CAPS = ['subscription.read', 'subscription.suspend', 'subscription.limits', 'subscription.delete', 'service.read', 'service.control', 'service.deploy', 'domain.read', 'domain.manage', 'customer.create', 'customer.suspend', 'customer.update', 'serviceplan.read', 'system.read', 'help.read', 'backup.read', 'automation.read']
const now = new Date().toISOString()
const sub = (i, status = 'active') => ({
  id: `s${i}`, customerId: 'c1', customerName: 'Müller GmbH', planId: 'p1', planName: 'Business', name: `Abo ${i}`, status, isolation: 'standard', securityTier: 'standard',
  limits: { cpu: 2, memoryMB: 2048, diskGB: 20, maxServices: 10, maxDomains: 10, maxDatabases: 5 }, limitOverrides: {}, usage: { services: i % 5 }, projectCount: 1, permissions: ['subscription.suspend'], createdAt: now,
})
const subs = Array.from({ length: 9 }, (_, i) => sub(i + 1, i === 3 ? 'suspended' : 'active'))
const planItems = subs.slice(0, 6).map((s, i) => i === 3
  ? { id: s.id, name: s.name, outcome: 'skipped', reason: { code: 'subscription.suspended' } }
  : i === 5 ? { id: s.id, name: s.name, outcome: 'forbidden', reason: { code: 'auth.forbidden' } }
    : { id: s.id, name: s.name, outcome: 'would_change', preview: { from: 'active', to: 'suspended' } })
const plan = {
  action: 'bulk.subscription.suspend', destructive: false, resource: 'subscriptions', planHash: 'hash1', maxBatch: 200,
  steps: [{ key: 'plan.bulk_summary', params: { action: 'suspend', total: 6, wouldChange: 4, skipped: 1, forbidden: 1 } }, { key: 'plan.bulk_skipped', params: { count: 1 } }, { key: 'plan.bulk_forbidden', params: { count: 1 } }, { key: 'plan.stop_all_services', params: { count: 7 } }],
  totals: { total: 6, wouldChange: 4, skipped: 1, forbidden: 1 }, items: planItems,
}
const op = (status) => ({
  id: 'bulk1', resource: 'subscriptions', action: 'suspend', status, onError: 'continue', concurrency: 5, createdAt: now, startedAt: now, finishedAt: status === 'running' ? null : now,
  initiatedBy: { userId: 'u1', name: 'Pat Betreiber' },
  totals: { total: 4, queued: 0, running: status === 'running' ? 1 : 0, succeeded: status === 'running' ? 2 : 3, failed: status === 'running' ? 0 : 1, skipped: 0, canceled: 0 },
  items: [
    { id: 's1', name: 'Abo 1', status: 'succeeded' }, { id: 's2', name: 'Abo 2', status: 'succeeded' },
    status === 'running' ? { id: 's3', name: 'Abo 3', status: 'running' } : { id: 's3', name: 'Abo 3', status: 'succeeded' },
    ...(status === 'running' ? [{ id: 's5', name: 'Abo 5', status: 'queued' }] : [{
      id: 's5', name: 'Abo 5', status: 'failed', error: { code: 'node.offline' },
      diagnosis: { state: 'node.offline', causeKey: 'error_state.node.offline.cause', evidence: [{ source: 'job:j9', time: now, text: 'dial tcp 10.0.0.5:7000: connect: connection refused' }], nextStep: { actionId: 'node.drain', key: 'error_state.node.offline.next' } },
    }]),
  ],
})
let confirmed = false

export async function install(page) {
  await page.route('**/api/v1/me', async (r) => {
    if (r.request().method() !== 'GET') return r.continue()
    await r.fulfill({ json: { id: 'u1', email: 'pat@example.test', name: 'Pat Betreiber', locale: 'de', capabilities: CAPS, memberships: [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: CAPS }], security: { mfaEnabled: true, passkeys: 0 } } })
  })
  await page.route('**/api/v1/subscriptions?**', (r) => r.fulfill({ json: { items: subs, total: 120, page: 1, perPage: 25 } }))
  await page.route('**/api/v1/bulk/subscriptions', async (r) => {
    const body = r.request().postDataJSON()
    if (!body.confirm) return r.fulfill({ json: plan })
    confirmed = true
    return r.fulfill({ status: 202, json: { id: 'bulk1', type: 'bulk.run', status: 'queued', createdAt: now } })
  })
  await page.route('**/api/v1/bulk/operations/bulk1', (r) => r.fulfill({ json: op(confirmed ? 'succeeded' : 'running') }))
  await page.route('**/api/v1/bulk/operations?**', (r) => r.fulfill({ json: { items: [op('succeeded'), { ...op('running'), id: 'bulk2', resource: 'services', action: 'restart' }], total: 2, page: 1, perPage: 25 } }))
  await page.route('**/api/v1/overview', (r) => r.fulfill({ json: { audience: 'operator', counts: {}, alerts: [], recentJobs: [] } }))
}

export const shots = [
  {
    name: 'bulk-selection', path: '/subscriptions',
    async before(page) {
      await page.waitForTimeout(800)
      await page.locator('thead input[type=checkbox]').check()
      await page.waitForTimeout(300)
    },
  },
  {
    name: 'bulk-preview', path: '/subscriptions',
    async before(page) {
      await page.waitForTimeout(800)
      await page.locator('thead input[type=checkbox]').check()
      await page.getByRole('button', { name: 'Sperren', exact: true }).first().click()
      await page.waitForTimeout(800)
    },
  },
  {
    name: 'bulk-result', path: '/bulk/bulk1',
    async before(page) { confirmed = true; await page.waitForTimeout(1200) },
  },
  { name: 'bulk-history', path: '/system/audit?tab=bulk', async before(page) { await page.waitForTimeout(1000) } },
]
